<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Refund;

/**
 * The refund a withdrawal of the selected lines would record, before it is submitted. The amounts are the
 * figures the request row stores, to the cent: like the stored columns, `taxRefund` includes the delivery VAT
 * that `shippingRefund` also contains, so `totalRefund` is not the plain sum of the other amounts.
 */
class RefundPreview
{
    /**
     * @param string $itemsSubtotal Net items refund.
     * @param string $taxRefund Items VAT plus delivery VAT.
     * @param string $shippingRefund Gross delivery refund; non-zero only for a withdrawal from the whole contract.
     * @param string $orderAdjustmentRefund Signed share of order-level adjustments.
     * @param string $totalRefund The refund total.
     * @param string $currency Order currency code.
     * @param list<array{order_item_id: int, qty: int, refund: string}> $lines Gross refund per withdrawn line.
     * @param list<int> $excludedItemIds Order items the withdrawal does not cover — not eligible, not offered,
     *        or declared with an opened seal — among the selected ones or, when the selection is empty or the
     *        store takes the whole order, among every line with units still held.
     */
    public function __construct(
        public readonly string $itemsSubtotal,
        public readonly string $taxRefund,
        public readonly string $shippingRefund,
        public readonly string $orderAdjustmentRefund,
        public readonly string $totalRefund,
        public readonly string $currency,
        public readonly array $lines,
        public readonly array $excludedItemIds,
    ) {
    }
}
