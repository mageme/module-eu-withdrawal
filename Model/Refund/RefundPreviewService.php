<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Refund;

use MageMe\EUWithdrawal\Api\EligibilityEngineInterface;
use MageMe\EUWithdrawal\Exception\ItemCapacityExceededException;
use MageMe\EUWithdrawal\Model\EligibilityRequestBuilder;
use MageMe\EUWithdrawal\Model\Request\MultiplePartialGuard;
use MageMe\EUWithdrawal\Model\Request\SelectionFilter;
use Magento\Framework\Exception\InputException;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * Prices a withdrawal selection the way request creation does — same eligibility, same line and seal
 * filtering, same calculator and the same holds of other active requests — without recording anything.
 * The caller is responsible for establishing that the consumer may see the order.
 */
class RefundPreviewService
{
    private const ZERO = '0.00';

    /**
     * Constructor.
     *
     * @param EligibilityRequestBuilder $requestBuilder
     * @param EligibilityEngineInterface $eligibilityEngine
     * @param SelectionFilter $selectionFilter
     * @param MultiplePartialGuard $guard
     * @param RefundCalculator $calculator
     */
    public function __construct(
        private readonly EligibilityRequestBuilder $requestBuilder,
        private readonly EligibilityEngineInterface $eligibilityEngine,
        private readonly SelectionFilter $selectionFilter,
        private readonly MultiplePartialGuard $guard,
        private readonly RefundCalculator $calculator,
    ) {
    }

    /**
     * A selection that submission would refuse for its quantities is refused the same way. A refused order,
     * or a selection with nothing left to withdraw, previews as zero.
     *
     * @param OrderInterface $order
     * @param array<int, int> $items order_item_id => qty. Empty = every unit still held per eligible line.
     * @param array<int, bool> $sealAnswers sealed subject order_item_id => opened?
     * @return RefundPreview
     * @throws InputException when a quantity is not a positive integer
     * @throws ItemCapacityExceededException when a quantity exceeds what the consumer still holds,
     *         other active requests' holds included
     */
    public function preview(OrderInterface $order, array $items, array $sealAnswers = []): RefundPreview
    {
        foreach ($items as $oid => $qty) {
            if (!is_int($qty) || $qty <= 0) {
                throw InputException::invalidFieldValue(
                    sprintf('qty of order item %d', (int) $oid),
                    is_scalar($qty) ? (string) $qty : get_debug_type($qty),
                );
            }
        }

        $eligibility = $this->eligibilityEngine->evaluate(
            $this->requestBuilder->build($order, (int) $order->getStoreId()),
        );
        $orderDecision = $eligibility->getOrderDecision();
        $selected = $orderDecision->isFinal() && !$orderDecision->isEligible()
            ? []
            : $this->selectionFilter->apply($order, $items, $sealAnswers, $eligibility);

        $considered = $this->selectionFilter->usesClientSelection($order, $items)
            ? $items
            : $this->selectionFilter->unitsStillHeld($order);
        $excluded = [];
        foreach (array_keys($considered) as $oid) {
            if (!isset($selected[(int) $oid])) {
                $excluded[] = (int) $oid;
            }
        }

        $currency = (string) $order->getOrderCurrencyCode();
        if ($selected === []) {
            return new RefundPreview(self::ZERO, self::ZERO, self::ZERO, self::ZERO, self::ZERO, $currency, [], $excluded);
        }

        $heldByOid = $this->guard->getActiveHolds($order, null);
        $this->guard->assertCapacityWithoutLock($order, $selected, $heldByOid);
        $breakdown = $this->calculator->calculate($order, $selected, $eligibility, $heldByOid);

        $lines = [];
        foreach ($breakdown->getItems() as $line) {
            $lines[] = [
                'order_item_id' => $line->orderItemId,
                'qty' => $line->qty,
                'refund' => $this->money($line->lineSubtotal + $line->lineTax),
            ];
        }

        return new RefundPreview(
            itemsSubtotal: $this->money($breakdown->getItemsSubtotal()),
            taxRefund: $this->money($breakdown->getTaxRefund() + $breakdown->getShippingTaxRefund()),
            shippingRefund: $this->money($breakdown->getShippingRefund()),
            orderAdjustmentRefund: $this->money($breakdown->getOrderAdjustmentRefund()),
            totalRefund: $this->money($breakdown->getTotal()),
            currency: $currency,
            lines: $lines,
            excludedItemIds: $excluded,
        );
    }

    /**
     * The value a 4-decimal request column stores, shown to the cent the way the receipt shows it.
     *
     * @param float $amount
     * @return string
     */
    private function money(float $amount): string
    {
        return number_format(round($amount, 4), 2, '.', '');
    }
}
