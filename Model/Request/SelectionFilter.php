<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Request;

use MageMe\EUWithdrawal\Api\Data\EligibilityDecisionInterface;
use MageMe\EUWithdrawal\Api\Data\EligibilityResultInterface;
use MageMe\EUWithdrawal\Model\Frontend\SelectionModeConfig;
use MageMe\EUWithdrawal\Model\Item\ReturnableItemsResolver;
use MageMe\EUWithdrawal\Model\Refund\BundleRefundedQtyResolver;
use MageMe\EUWithdrawal\Model\Seal\BundleSealReducer;
use MageMe\EUWithdrawal\Model\Seal\BundleSealSubjectResolver;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * The lines and quantities a withdrawal of an order covers, from the consumer's
 * selection and seal declarations. Shared by request creation and the refund
 * preview, so the preview prices exactly what a request would record.
 */
class SelectionFilter
{
    /**
     * Constructor.
     *
     * @param SelectionModeConfig $selectionModeConfig
     * @param ReturnableItemsResolver $returnableItems
     * @param MultiplePartialGuard $guard
     * @param BundleRefundedQtyResolver $refundedQty
     * @param BundleSealSubjectResolver $sealSubjects
     * @param BundleSealReducer $sealReducer
     */
    public function __construct(
        private readonly SelectionModeConfig $selectionModeConfig,
        private readonly ReturnableItemsResolver $returnableItems,
        private readonly MultiplePartialGuard $guard,
        private readonly BundleRefundedQtyResolver $refundedQty,
        private readonly BundleSealSubjectResolver $sealSubjects,
        private readonly BundleSealReducer $sealReducer,
    ) {
    }

    /**
     * @param OrderInterface $order
     * @param array<int, int> $items order_item_id => qty. Empty = every unit still held per eligible line.
     * @param array<int, bool> $sealAnswers sealed subject order_item_id => opened?
     * @param EligibilityResultInterface $eligibility
     * @return array<int, int> order_item_id => qty; empty when nothing is left to withdraw
     */
    public function apply(
        OrderInterface $order,
        array $items,
        array $sealAnswers,
        EligibilityResultInterface $eligibility,
    ): array {
        // Resolve items: explicit from input, or "all eligible x full qty" default.
        // Both paths drop Art.16-ineligible items (custom-made 16(c), perishable
        // 16(d)) so they are never recorded or refunded — the disabled item-selector
        // row omits them client-side; this is the server-side guarantee.
        // In full-order mode the client selection is ignored: the request always
        // covers every returnable item, enforced server-side and not just in the UI.
        $items = $this->usesClientSelection($order, $items)
            ? $this->filterEligibleItems($items, $eligibility->getItemDecisions(), $order)
            : $this->defaultFullEligibleItems($order, $eligibility->getItemDecisions());

        if ($items === []) {
            return [];
        }

        // Seal exclusion (exclude-only): drop any selected line whose sealed subject
        // was declared opened. The client removes broken-seal items from its own
        // selection, so the server enforces the exclusion for any broken-declared
        // line that still reaches it, without demanding an answer for every sealed
        // line. The sealed-item->line mapping is selection-based, matching the
        // storefront's data-bundle-parent-id wiring.
        $selectedLineIds = [];
        foreach (array_keys($items) as $oid) {
            $selectedLineIds[(int) $oid] = true;
        }
        $sealSubjects = $this->sealSubjects->resolve($order, $selectedLineIds);
        foreach ($this->sealReducer->excludedLineItemIds($sealSubjects, $sealAnswers, $selectedLineIds, false) as $lineId) {
            unset($items[$lineId]);
        }

        return $items;
    }

    /**
     * Whether apply() works from the given selection, or from every unit still held because the selection
     * is empty or the store runs in full-order mode.
     *
     * @param OrderInterface $order
     * @param array<int, int> $items order_item_id => qty
     * @return bool
     */
    public function usesClientSelection(OrderInterface $order, array $items): bool
    {
        return $items !== [] && !$this->selectionModeConfig->isFullOrderMode((int) $order->getStoreId());
    }

    /**
     * Every unit the consumer still holds per returnable line, before eligibility and seal declarations:
     * the lines apply() starts from when it does not use the given selection.
     *
     * @param OrderInterface $order
     * @return array<int, int> order_item_id => qty, lines with nothing left omitted
     */
    public function unitsStillHeld(OrderInterface $order): array
    {
        $held = $this->guard->getActiveHolds($order, null);
        $items = [];
        foreach ($this->returnableItems->resolve($order) as $oi) {
            $oid = (int) $oi->getItemId();
            $returnable = (int) ((float) $oi->getQtyOrdered()
                - (float) ($oi->getQtyCanceled() ?? 0.0)
                - $this->refundedQty->refundedQty($order, $oi))
                - (int) ($held[$oid] ?? 0);
            if ($returnable > 0) {
                $items[$oid] = $returnable;
            }
        }
        return $items;
    }

    /**
     * Keep only explicitly-selected items that are (a) a current returnable unit
     * for this order and (b) not Art.16-denied. Intersecting the submitted oids
     * with the resolver's returnable set rejects any oid the form never offered
     * — a bundle parent in per-component mode, a bundle child in whole-bundle
     * mode, or an injected oid — which would otherwise double-refund the goods.
     *
     * @param array<int, int> $items order_item_id => qty
     * @param array<int, EligibilityDecisionInterface> $decisions
     * @return array<int, int>
     */
    private function filterEligibleItems(array $items, array $decisions, OrderInterface $order): array
    {
        $allowed = [];
        foreach ($this->returnableItems->resolve($order) as $oi) {
            $allowed[(int) $oi->getItemId()] = true;
        }

        $out = [];
        foreach ($items as $oid => $qty) {
            if (!isset($allowed[(int) $oid])) {
                continue;
            }
            $decision = $decisions[(int) $oid] ?? null;
            if ($decision !== null && !$decision->isEligible()) {
                continue;
            }
            $out[$oid] = $qty;
        }
        return $out;
    }

    /**
     * Full-order mode: every unit the consumer still holds, per eligible line.
     * "Still holds" excludes units cancelled before invoice, refunded by a native
     * credit memo, or already claimed by another active request — requesting the
     * raw ordered qty would exceed capacity and dead-lock full-order mode on any
     * order that has ever had one unit cancelled or refunded.
     *
     * @param array<int, EligibilityDecisionInterface> $decisions
     * @return array<int, int>
     */
    private function defaultFullEligibleItems(OrderInterface $order, array $decisions): array
    {
        $items = [];
        foreach ($this->unitsStillHeld($order) as $oid => $qty) {
            $d = $decisions[$oid] ?? null;
            if ($d !== null && !$d->isEligible()) {
                continue;
            }
            $items[$oid] = $qty;
        }
        return $items;
    }
}
