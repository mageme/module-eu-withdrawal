<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Refund;

use MageMe\EUWithdrawal\Model\Item\ItemAmounts;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo\CollectionFactory as CreditmemoCollectionFactory;
use Magento\Tax\Model\Calculation as TaxCalculation;
use Magento\Tax\Model\Config as TaxConfig;

/**
 * What the consumer actually paid for delivery.
 *
 * A cart rule with "apply to shipping" leaves `shipping_amount` at the carrier's
 * quote and records the reduction in `shipping_discount_amount`, exactly as it
 * does for an order line. `shipping_tax_amount` is already the tax on the
 * discounted carriage. Reading the raw amount therefore over-states the delivery
 * refund and leaves the difference to be prorated across the returned items.
 *
 * The ordinary Free Shipping action does not go through here: the carrier itself
 * returns `shipping_amount = 0` and no discount is recorded.
 *
 * Returns `ItemAmounts` because carriage obeys the same four-field algebra as an
 * order line — `net() = amount - discount + compensation`, `taxTotal() = tax` —
 * and both must round the same way. Only `rowTotal` reads oddly here; nothing
 * consumes it directly.
 */
class ShippingAmountResolver
{
    /**
     * Constructor.
     *
     * @param TaxConfig $taxConfig
     * @param CreditmemoCollectionFactory $creditmemoCollectionFactory
     */
    public function __construct(
        private readonly TaxConfig $taxConfig,
        private readonly CreditmemoCollectionFactory $creditmemoCollectionFactory,
    ) {
    }

    /**
     * Resolve.
     *
     * @param OrderInterface $order
     * @return ItemAmounts
     */
    public function resolve(OrderInterface $order): ItemAmounts
    {
        return new ItemAmounts(
            rowTotal: (float) $order->getShippingAmount(),
            discount: (float) $order->getShippingDiscountAmount(),
            tax: (float) $order->getShippingTaxAmount(),
            discountTaxCompensation: (float) $order->getShippingDiscountTaxCompensationAmount(),
        );
    }

    /**
     * The part of the paid delivery a withdrawal may still refund, in the cents
     * Magento's credit memo for the remaining carriage refunds. A native credit
     * memo can refund carriage on its own, leaving every item quantity intact —
     * a subsequent full withdrawal would otherwise pay the delivery a second time.
     *
     * Magento books the refund against the **pre-discount** carriage
     * (`Creditmemo\Total\Shipping` allows `shipping_amount - shipping_refunded`)
     * and prices the memo for that remainder by its share of the carriage:
     * - `Creditmemo\Total\Discount` prorates the delivery discount and leaves it
     *   unrounded. Every other memo component is whole cents, so the refund,
     *   rounded once, pays the cents of `carriage - discount`. Which share it
     *   prorates by follows the store's sales display of shipping: see
     *   discountLeft().
     * - `Creditmemo\Total\Tax` prorates the delivery tax and its compensation and
     *   rounds them in that order, carrying the first remainder into the second
     *   (`roundPrice()` delta rounding): together the cents of
     *   `(tax + compensation) x share`. On the memo that refunds everything still
     *   refundable it caps each at what the order has left to refund, which an
     *   earlier memo's rounding can have brought below the share.
     *
     * This is the only rounding of the delivery: the server, the receipt and the
     * storefront summary all read these cents.
     *
     * @param OrderInterface $order
     * @param bool $lastMemo whether the withdrawal takes everything still refundable on the order, so its memo
     *        is the last one
     * @return ItemAmounts
     */
    public function resolveRefundable(OrderInterface $order, bool $lastMemo): ItemAmounts
    {
        $quoted = (float) $order->getShippingAmount();
        if ($quoted <= 0.0) {
            return new ItemAmounts(0.0, 0.0, 0.0, 0.0);
        }

        $remainingCarriage = max(0.0, $quoted - (float) $order->getShippingRefunded());
        if ($remainingCarriage <= 0.0) {
            // No carriage left, so no tax on it either — whatever the
            // accumulators say. Data can be inconsistent; money must not be.
            return new ItemAmounts(0.0, 0.0, 0.0, 0.0);
        }
        $unrefundedShare = min(1.0, $remainingCarriage / $quoted);

        $net = max(0.0, $this->cents(
            $remainingCarriage - $this->discountLeft($order, $remainingCarriage, $quoted),
        ));
        $proratedTax = (float) $order->getShippingTaxAmount() * $unrefundedShare;
        $tax = $this->cents($proratedTax);
        $compensation = $this->cents(
            (float) $order->getShippingDiscountTaxCompensationAmount() * $unrefundedShare + $proratedTax - $tax,
        );
        if ($lastMemo) {
            $compensationLeft = (float) $order->getShippingDiscountTaxCompensationAmount()
                - $this->refundedShippingCompensation($order);
            $tax = min($tax, (float) $order->getShippingTaxAmount() - (float) $order->getShippingTaxRefunded());
            $compensation = min($compensation, $compensationLeft);
        }

        return new ItemAmounts(
            rowTotal: $remainingCarriage,
            discount: $remainingCarriage - $net,
            tax: max(0.0, $tax),
            discountTaxCompensation: max(0.0, $compensation),
        );
    }

    /**
     * The shipping amount, in base currency, to post a credit memo for the
     * delivery left with: core's own maximum for it, so core refunds all of it
     * and prorates the discount the way resolveRefundable() does. Null when the
     * store shows shipping incl. tax but the order recorded no gross; the memo
     * then keeps core's default.
     *
     * @param OrderInterface $order
     * @return float|null
     */
    public function creditmemoShippingAmount(OrderInterface $order): ?float
    {
        $allowed = $this->allowedShipping($order, true);

        return $allowed === null ? null : $this->cents($allowed);
    }

    /**
     * The delivery discount the credit memo for the remaining carriage takes back.
     *
     * Core prorates it by the shipping amount the memo is posted with
     * (`Creditmemo\Total\Discount`): the carriage left over the carriage when
     * sales show shipping excl. tax, the gross still allowed over the gross when
     * they show it incl. tax — which can land a cent apart.
     *
     * @param OrderInterface $order
     * @param float $remainingCarriage
     * @param float $quoted
     * @return float
     */
    private function discountLeft(OrderInterface $order, float $remainingCarriage, float $quoted): float
    {
        $discount = (float) $order->getShippingDiscountAmount();
        $inclTax = (float) $order->getShippingInclTax();
        if ($discount <= 0.0 || $inclTax <= 0.0 || !$this->showsShippingInclTax($order)) {
            return $remainingCarriage * $discount / $quoted;
        }

        return (float) $this->allowedShipping($order, false) * $discount / $inclTax;
    }

    /**
     * The shipping amount core's credit memo allows for the delivery left
     * (`Creditmemo\Total\Shipping`): the carriage left when sales show shipping
     * excl. tax; when they show it incl. tax, the gross less every earlier
     * memo's gross (tax after discount) or less the refunded carriage and its
     * tax (tax before discount). Null when that gross was never recorded.
     *
     * @param OrderInterface $order
     * @param bool $base base currency rather than order currency
     * @return float|null
     */
    private function allowedShipping(OrderInterface $order, bool $base): ?float
    {
        $carriage = $base ? (float) $order->getBaseShippingAmount() : (float) $order->getShippingAmount();
        $refunded = $base ? (float) $order->getBaseShippingRefunded() : (float) $order->getShippingRefunded();
        if (!$this->showsShippingInclTax($order)) {
            return max(0.0, $carriage - $refunded);
        }

        $inclTax = $base ? (float) $order->getBaseShippingInclTax() : (float) $order->getShippingInclTax();
        if ($inclTax <= 0.0) {
            return null;
        }
        $taxRefunded = $base ? (float) $order->getBaseShippingTaxRefunded() : (float) $order->getShippingTaxRefunded();
        $refundedInclTax = $this->isTaxAfterDiscount((int) $order->getStoreId())
            ? $this->refundedShippingInclTax($order, $base)
            : $refunded + $taxRefunded;

        return max(0.0, $inclTax - $refundedInclTax);
    }

    /**
     * Whether the store shows shipping incl. tax in sales, which makes core read a credit memo's shipping amount as
     * a gross.
     *
     * @param OrderInterface $order
     * @return bool
     */
    private function showsShippingInclTax(OrderInterface $order): bool
    {
        return $this->taxConfig->displaySalesShippingInclTax((int) $order->getStoreId());
    }

    /**
     * Whether tax is calculated after discount.
     *
     * @param int $storeId
     * @return bool
     */
    private function isTaxAfterDiscount(int $storeId): bool
    {
        return in_array($this->taxConfig->getCalculationSequence($storeId), [
            TaxCalculation::CALC_TAX_AFTER_DISCOUNT_ON_EXCL,
            TaxCalculation::CALC_TAX_AFTER_DISCOUNT_ON_INCL,
        ], true);
    }

    /**
     * Delivery tax compensation the order's credit memos have refunded so far. A memo books it with the items'
     * compensation, so it is the order's refunded compensation less the items'.
     *
     * @param OrderInterface $order
     * @return float
     */
    private function refundedShippingCompensation(OrderInterface $order): float
    {
        $refunded = (float) $order->getDiscountTaxCompensationRefunded();
        foreach ($order->getItems() ?? [] as $item) {
            $refunded -= (float) $item->getDiscountTaxCompensationRefunded();
        }

        return $refunded;
    }

    /**
     * Shipping incl. tax the order's credit memos have refunded so far.
     *
     * @param OrderInterface $order
     * @param bool $base base currency rather than order currency
     * @return float
     */
    private function refundedShippingInclTax(OrderInterface $order, bool $base): float
    {
        if ((float) $order->getShippingRefunded() <= 0.0) {
            return 0.0;
        }
        $memos = $this->creditmemoCollectionFactory->create();
        $memos->setOrderFilter((int) $order->getEntityId());
        $refunded = 0.0;
        foreach ($memos->getItems() as $memo) {
            $refunded += $base ? (float) $memo->getBaseShippingInclTax() : (float) $memo->getShippingInclTax();
        }

        return $refunded;
    }

    /**
     * Rounds as Magento's price currency does for a credit memo.
     *
     * @param float $amount
     * @return float
     */
    private function cents(float $amount): float
    {
        return round($amount, 2);
    }
}
