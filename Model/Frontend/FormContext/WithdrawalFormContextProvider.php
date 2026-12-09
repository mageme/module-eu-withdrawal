<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Frontend\FormContext;

use MageMe\EUWithdrawal\Api\Data\RequestInterface as WithdrawalRequestInterface;
use MageMe\EUWithdrawal\Api\EligibilityEngineInterface;
use MageMe\EUWithdrawal\Api\Seal\SealKindResolverInterface;
use MageMe\EUWithdrawal\Exception\NoDeliveryInfoException;
use MageMe\EUWithdrawal\Model\Customer\CustomerIdentity;
use MageMe\EUWithdrawal\Model\Customer\OrderWithdrawalHistoryService;
use MageMe\EUWithdrawal\Model\Customer\WithdrawalRequestView;
use MageMe\EUWithdrawal\Model\EligibilityRequestBuilder;
use MageMe\EUWithdrawal\Model\Frontend\OrderEligibilityResolver;
use MageMe\EUWithdrawal\Model\Frontend\PeriodDaysConfigReader;
use MageMe\EUWithdrawal\Model\Frontend\ReasonsConfigReader;
use MageMe\EUWithdrawal\Model\Frontend\SelectionModeConfig;
use MageMe\EUWithdrawal\Model\Frontend\TaxDisplayConfig;
use MageMe\EUWithdrawal\Model\Item\BundleContentsViewAssembler;
use MageMe\EUWithdrawal\Model\Item\ExclusionReason;
use MageMe\EUWithdrawal\Model\Item\OrderPartialStateCalculator;
use MageMe\EUWithdrawal\Model\Item\RemainingItemState;
use MageMe\EUWithdrawal\Model\Period\DeliveryDateResolver;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Data of the item-selection step for one order: the returnable lines with
 * their quantities, prices, exclusions and seal questions, and the order-level
 * facts and texts around them. The storefront blocks and the API read the same
 * figures from here.
 *
 * The caller resolves the order and decides whether the visitor may see it.
 */
class WithdrawalFormContextProvider
{
    private const XML_PATH_SHIPPING_INFO_TEXT = 'mageme_eu_withdrawal/frontend/review/shipping_info_text';
    private const XML_PATH_RETURN_POLICY_URL = 'mageme_eu_withdrawal/frontend/review/return_policy_url';
    private const SEAL_NONE = 'none';

    /**
     * Evaluated lines per loaded order object: the cache ends with the order, so a provider that outlives the request
     * (application server) never serves a later request's order from it. Each entry is a one-element list, so an
     * order without delivery information (null) is cached too.
     *
     * @var \WeakMap<OrderInterface, array{0: RemainingItemState[]|null}>
     */
    private \WeakMap $statesByOrder;

    /**
     * Constructor.
     *
     * @param EligibilityRequestBuilder $eligibilityRequestBuilder
     * @param EligibilityEngineInterface $eligibilityEngine
     * @param OrderPartialStateCalculator $stateCalculator
     * @param SealKindResolverInterface $sealKindResolver
     * @param ReasonsConfigReader $reasonsConfig
     * @param OrderEligibilityResolver $eligibilityResolver
     * @param PeriodDaysConfigReader $periodDays
     * @param DeliveryDateResolver $deliveryDate
     * @param BundleContentsViewAssembler $bundleContentsView
     * @param TaxDisplayConfig $taxDisplay
     * @param SelectionModeConfig $selectionMode
     * @param ScopeConfigInterface $scopeConfig
     * @param UrlInterface $urlBuilder
     * @param OrderWithdrawalHistoryService $historyService
     */
    public function __construct(
        private readonly EligibilityRequestBuilder $eligibilityRequestBuilder,
        private readonly EligibilityEngineInterface $eligibilityEngine,
        private readonly OrderPartialStateCalculator $stateCalculator,
        private readonly SealKindResolverInterface $sealKindResolver,
        private readonly ReasonsConfigReader $reasonsConfig,
        private readonly OrderEligibilityResolver $eligibilityResolver,
        private readonly PeriodDaysConfigReader $periodDays,
        private readonly DeliveryDateResolver $deliveryDate,
        private readonly BundleContentsViewAssembler $bundleContentsView,
        private readonly TaxDisplayConfig $taxDisplay,
        private readonly SelectionModeConfig $selectionMode,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly UrlInterface $urlBuilder,
        private readonly OrderWithdrawalHistoryService $historyService,
    ) {
        $this->statesByOrder = new \WeakMap();
    }

    /**
     * Build the item-selection step data for an order.
     *
     * @param OrderInterface $order
     * @return WithdrawalFormContext
     */
    public function build(OrderInterface $order): WithdrawalFormContext
    {
        $orderId = (int) $order->getEntityId();
        $storeId = (int) $order->getStoreId();
        $deliveredAt = $this->deliveredAt($order);

        $items = [];
        foreach ($this->states($order) ?? [] as $state) {
            $items[] = $this->formItem($order, $state);
        }

        $pendingRequests = [];
        $requests = $this->historyService->listForOrder($orderId, new CustomerIdentity(null, $orderId));
        foreach ($this->pendingRequestsByItem($requests) as $orderItemId => $list) {
            $pendingRequests[$orderItemId] = array_map(static fn (array $r): string => $r['incrementId'], $list);
        }

        return new WithdrawalFormContext(
            orderEntityId: $orderId,
            orderNumber: (string) $order->getIncrementId(),
            storeId: $storeId,
            currency: (string) $order->getOrderCurrencyCode(),
            placedAt: (string) $order->getCreatedAt(),
            deliveredAt: $deliveredAt,
            awaitingDelivery: $deliveredAt === null,
            deadlineIsoUtc: $this->eligibilityResolver->resolve($orderId)->deadlineIsoUtc,
            periodDays: $this->periodDays($storeId),
            blockingReason: $this->blockingReason($order),
            fullOrderMode: $this->selectionMode->isFullOrderMode($storeId),
            items: $items,
            reasons: $this->reasons($storeId),
            otherReasonEnabled: $this->isOtherReasonEnabled($storeId),
            returnShippingNotice: $this->returnShippingNotice($storeId),
            returnPolicyUrl: $this->returnPolicyUrl($storeId),
            refundPolicyText: $this->refundPolicyText(),
            taxInclDisplay: $this->taxDisplay->showsGrossFigures($storeId),
            taxLineHidden: $this->taxDisplay->isTaxFoldedIntoTotal($storeId),
            pendingRequests: $pendingRequests,
        );
    }

    /**
     * Remaining-quantity state of every returnable line, or null when the
     * engine cannot evaluate the order yet (no delivery information).
     * Evaluated once per loaded order object.
     *
     * @param OrderInterface $order
     * @return RemainingItemState[]|null
     */
    public function states(OrderInterface $order): ?array
    {
        if (!isset($this->statesByOrder[$order])) {
            try {
                $result = $this->eligibilityEngine->evaluate($this->eligibilityRequestBuilder->build($order));
                $this->statesByOrder[$order] = [$this->stateCalculator->calculate($order, $result, null)];
            } catch (NoDeliveryInfoException) {
                $this->statesByOrder[$order] = [null];
            }
        }
        return $this->statesByOrder[$order][0];
    }

    /**
     * What a whole-order withdrawal takes on this page: the remaining units of every eligible line, other active
     * requests' holds already left out.
     *
     * @param OrderInterface $order
     * @return array<int, int> order_item_id => qty
     */
    public function wholeOrderSelection(OrderInterface $order): array
    {
        $items = [];
        foreach ($this->states($order) ?? [] as $state) {
            if ($state->isEligible() && $state->remainingQty > 0) {
                $items[(int) $state->orderItemId] = (int) $state->remainingQty;
            }
        }

        return $items;
    }

    /**
     * Drop what was evaluated for an order, so the next read sees requests filed or cancelled since.
     *
     * @param int $orderId order entity ID
     * @return void
     */
    public function forget(int $orderId): void
    {
        $loaded = [];
        foreach ($this->statesByOrder as $order => $states) {
            if ((int) $order->getEntityId() === $orderId) {
                $loaded[] = $order;
            }
        }
        foreach ($loaded as $order) {
            unset($this->statesByOrder[$order]);
        }
    }

    /**
     * Gross per-unit price of a line — the amount actually refunded, matching
     * the confirmation page and the receipt, whatever the store's sales-price
     * display setting.
     *
     * @param RemainingItemState $state
     * @param ?OrderItemInterface $orderItem The line's order item.
     * @return float
     */
    public function unitPrice(RemainingItemState $state, ?OrderItemInterface $orderItem): float
    {
        $net = (float) $state->unitDisplayPrice;
        if ($orderItem === null) {
            return $net;
        }
        $ordered = (float) $orderItem->getQtyOrdered();
        if ($ordered <= 0.0) {
            return $net;
        }
        $unitTax = round((float) $state->rowTaxAmount / $ordered, 4, PHP_ROUND_HALF_EVEN);
        return round($net + $unitTax, 4, PHP_ROUND_HALF_EVEN);
    }

    /**
     * Seal question kind of an order item's own product: 'hygiene' for
     * Art. 16(e), 'av' for Art. 16(i), or null when no seal gate applies.
     *
     * @param OrderInterface $order
     * @param ?OrderItemInterface $orderItem
     * @return ?string
     */
    public function sealKind(OrderInterface $order, ?OrderItemInterface $orderItem): ?string
    {
        if ($orderItem === null) {
            return null;
        }
        $productId = (int) $orderItem->getProductId();
        if ($productId <= 0) {
            return null;
        }
        return $this->sealKindResolver->resolve($productId, (int) $order->getStoreId())->questionKind();
    }

    /**
     * The seal subject for a returnable line: the order-item id the answer must be
     * keyed by, and the question kind. A configurable's sealed simple variant — or,
     * for a bundle returned as a single unit, the first sealed component — keys the
     * answer by that child's own order-item id (which still gates this parent line
     * server-side), so the whole bundle carries one seal question; a self-sealed
     * line keys by itself. Null when nothing on the line is sealed.
     *
     * @param OrderInterface $order
     * @param int $lineOrderItemId
     * @param ?OrderItemInterface $line The line's order item.
     * @return array{subjectItemId: int, kind: string}|null
     */
    public function lineSeal(OrderInterface $order, int $lineOrderItemId, ?OrderItemInterface $line): ?array
    {
        $ownKind = $this->sealKind($order, $line);
        if ($ownKind !== null) {
            return ['subjectItemId' => $lineOrderItemId, 'kind' => $ownKind];
        }

        if ($line === null || !in_array($line->getProductType(), ['configurable', 'bundle'], true)) {
            return null;
        }

        $storeId = (int) $order->getStoreId();
        foreach ($order->getAllItems() as $child) {
            if ((int) ($child->getParentItemId() ?? 0) !== $lineOrderItemId) {
                continue;
            }
            $productId = (int) $child->getProductId();
            $kind = $productId > 0
                ? $this->sealKindResolver->resolve($productId, $storeId)->questionKind()
                : null;
            if ($kind !== null) {
                return ['subjectItemId' => (int) $child->getItemId(), 'kind' => $kind];
            }
        }

        return null;
    }

    /**
     * Selected options of an order item: configurable attributes, then custom options.
     *
     * @param ?OrderItemInterface $orderItem
     * @return array<int, array{label: string, value: string}>
     */
    public function optionRows(?OrderItemInterface $orderItem): array
    {
        if ($orderItem === null) {
            return [];
        }
        $productOptions = $orderItem->getProductOptions();
        if (!is_array($productOptions)) {
            return [];
        }
        $out = [];
        // Configurable-product selections (e.g. Size, Color).
        foreach (($productOptions['attributes_info'] ?? []) as $row) {
            if (!is_array($row) || !isset($row['label'], $row['value'])) {
                continue;
            }
            $out[] = ['label' => (string) $row['label'], 'value' => (string) $row['value']];
        }
        // Custom-option selections (drop-down / text / etc.).
        foreach (($productOptions['options'] ?? []) as $row) {
            if (!is_array($row) || !isset($row['label'], $row['value'])) {
                continue;
            }
            $out[] = ['label' => (string) $row['label'], 'value' => (string) $row['value']];
        }
        return $out;
    }

    /**
     * Comma-joined selected option values of an order item, or ''.
     *
     * @param ?OrderItemInterface $orderItem
     * @return string
     */
    public function optionSummary(?OrderItemInterface $orderItem): string
    {
        return implode(', ', array_map(static fn (array $o) => $o['value'], $this->optionRows($orderItem)));
    }

    /**
     * SKU shown for a line. A bundle parent's order-item SKU is the base SKU
     * concatenated with every child SKU; the bundle product's own SKU is shown
     * instead. Other item types keep their order-item SKU.
     *
     * @param ?OrderItemInterface $orderItem
     * @param string $fallback
     * @return string
     */
    public function displaySku(?OrderItemInterface $orderItem, string $fallback): string
    {
        if ($orderItem === null || $orderItem->getProductType() !== 'bundle') {
            return $fallback;
        }
        $product = $orderItem->getProduct();
        $sku = $product !== null ? (string) $product->getSku() : '';

        return $sku !== '' ? $sku : $fallback;
    }

    /**
     * Configured withdrawal reasons, code => translated label, without "Other".
     *
     * @param ?int $storeId The order's store; null reads the current store.
     * @return array<string, string>
     */
    public function reasons(?int $storeId = null): array
    {
        $out = [];
        foreach ($this->reasonsConfig->getReasons($storeId) as $code => $label) {
            $out[$code] = (string) __($label);
        }
        return $out;
    }

    /**
     * Whether the free-text "Other" reason is offered.
     *
     * @param ?int $storeId The order's store; null reads the current store.
     * @return bool
     */
    public function isOtherReasonEnabled(?int $storeId = null): bool
    {
        return $this->reasonsConfig->isOtherEnabled($storeId);
    }

    /**
     * Translated label of an ExclusionReason code.
     *
     * @param string $code
     * @return string
     */
    public function exclusionLabel(string $code): string
    {
        return (string) __(ExclusionReason::getLabel($code));
    }

    /**
     * What sits inside each eligible whole-bundle line, keyed by the bundle
     * line's order-item id; lines that hold nothing to break out are absent.
     *
     * @param OrderInterface $order
     * @return array<int, array<string, mixed>>
     */
    public function bundleContentsPreview(OrderInterface $order): array
    {
        $out = [];
        foreach ($this->states($order) ?? [] as $state) {
            if (!$state->isEligible() || $state->remainingQty <= 0) {
                continue;
            }
            $preview = $this->bundleContentsView->previewFor($order, $state);
            if ($preview !== null) {
                $out[(int) $state->orderItemId] = $preview;
            }
        }
        return $out;
    }

    /**
     * Order item id => pending requests covering it. An item can be covered by
     * several pending requests at once when the customer re-submits without
     * cancelling the previous one. Approved requests are final and left out.
     *
     * @param WithdrawalRequestView[] $requests
     * @return array<int, array<int, array{requestId:int, incrementId:string, status:string, cancellable:bool, qty:int}>>
     */
    public function pendingRequestsByItem(array $requests): array
    {
        $map = [];
        foreach ($requests as $req) {
            if ($req->status !== WithdrawalRequestInterface::STATUS_PENDING) {
                continue;
            }
            foreach ($req->items as $item) {
                $oid = (int) ($item['order_item_id'] ?? 0);
                if ($oid <= 0) {
                    continue;
                }
                $map[$oid][] = [
                    'requestId' => $req->requestId,
                    'incrementId' => $req->incrementId,
                    'status' => $req->status,
                    'cancellable' => $req->cancellable,
                    'qty' => (int) ($item['qty'] ?? 0),
                ];
            }
        }
        return $map;
    }

    /**
     * Order-level hard-deny reason, or null when the order is withdrawable.
     *
     * @param OrderInterface $order
     * @return ?string
     */
    public function blockingReason(OrderInterface $order): ?string
    {
        return $this->eligibilityResolver->orderLevelDenyReason((int) $order->getEntityId());
    }

    /**
     * Configured withdrawal-period length in days.
     *
     * @param ?int $storeId The order's store; null reads the current store.
     * @return int
     */
    public function periodDays(?int $storeId = null): int
    {
        return $this->periodDays->getDays($storeId);
    }

    /**
     * Recorded delivery time (UTC, as stored), or null while awaiting delivery.
     *
     * @param OrderInterface $order
     * @return ?string
     */
    public function deliveredAt(OrderInterface $order): ?string
    {
        return $this->deliveryDate->resolve($order);
    }

    /**
     * Admin-configured return-shipping notice, translated when the wording has
     * a locale entry; '' when not configured.
     *
     * @param ?int $storeId The order's store; null reads the current store.
     * @return string
     */
    public function returnShippingNotice(?int $storeId = null): string
    {
        $raw = trim((string) $this->scopeConfig->getValue(
            self::XML_PATH_SHIPPING_INFO_TEXT,
            ScopeInterface::SCOPE_STORE,
            $storeId,
        ));
        return $raw === '' ? '' : (string) __($raw);
    }

    /**
     * Return-policy link: an absolute http(s) URL as configured, or a
     * path relative to that store turned into a full URL; '' when not configured.
     *
     * @param ?int $storeId The order's store; null reads the current store.
     * @return string
     */
    public function returnPolicyUrl(?int $storeId = null): string
    {
        $raw = trim((string) $this->scopeConfig->getValue(
            self::XML_PATH_RETURN_POLICY_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId,
        ));
        if ($raw === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $raw) === 1) {
            return $raw;
        }
        return $this->urlBuilder->getUrl(ltrim($raw, '/'), $storeId !== null ? ['_scope' => $storeId] : []);
    }

    /**
     * When and how the refund is paid.
     *
     * @return string
     */
    public function refundPolicyText(): string
    {
        return (string) __(
            'We refund you no later than 14 days after we received your withdrawal. We may wait until we have the items back or you have shown that you sent them, whichever comes first. The refund goes to your original payment method.'
        );
    }

    /**
     * Map one line state onto its form item.
     *
     * @param OrderInterface $order
     * @param RemainingItemState $state
     * @return FormItem
     */
    private function formItem(OrderInterface $order, RemainingItemState $state): FormItem
    {
        $orderItemId = (int) $state->orderItemId;
        $orderItem = $order->getItemById($orderItemId);
        $orderItem = $orderItem instanceof OrderItemInterface ? $orderItem : null;
        $parentId = $orderItem?->getParentItemId();
        $eligible = $state->isEligible();
        $seal = $eligible ? $this->lineSeal($order, $orderItemId, $orderItem) : null;
        $code = $state->exclusionReason;

        $components = [];
        foreach ($this->bundleContentsView->previewFor($order, $state)['rows'] ?? [] as $row) {
            $components[] = ['sku' => $row['sku'], 'name' => $row['name'], 'qty' => $row['qty_per_unit']];
        }

        return new FormItem(
            orderItemId: $orderItemId,
            parentItemId: $parentId !== null ? (int) $parentId : null,
            sku: $this->displaySku($orderItem, (string) $state->sku),
            name: (string) $state->name,
            optionSummary: $this->optionSummary($orderItem),
            purchasedQty: (int) $state->purchasedQty,
            remainingQty: (int) $state->remainingQty,
            pendingQty: (int) $state->pendingQty,
            withdrawnQty: (int) $state->alreadyWithdrawnQty,
            unitPrice: $this->unitPrice($state, $orderItem),
            eligible: $eligible,
            exclusionCode: $code,
            exclusionLabel: $code !== null ? $this->exclusionLabel($code) : null,
            sealKind: $seal['kind'] ?? self::SEAL_NONE,
            sealSubjectItemId: $seal['subjectItemId'] ?? null,
            bundleComponents: $components,
        );
    }
}
