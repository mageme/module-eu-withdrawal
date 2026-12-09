<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Item;

/**
 * The monetary fields a returnable unit is worth, already attributed to that
 * unit. Mirrors Magento's own credit-memo arithmetic:
 * gross = row_total - discount + tax + discount_tax_compensation + FPT + FPT VAT.
 *
 * Split into net and VAT the way the credit memo books it: its tax is `tax` plus
 * the VAT on the fixed product tax; the discount tax compensation is not tax.
 * With prices incl. tax and tax after discount, Magento takes the discount off
 * the gross price, and the compensation is the VAT inside that discount, added
 * back so the totals reconcile. It is part of the net price paid.
 *
 * The fixed product tax sits outside `row_total` and outside `tax_amount` — its
 * own collector puts it straight into `grand_total`. It is money the consumer
 * paid for this line, so it belongs to this line and not to an order-level
 * remainder prorated by net value.
 */
class ItemAmounts
{
    /**
     * Constructor.
     *
     * @param float $rowTotal Ex-tax, before discount.
     * @param float $discount The discount as booked; with catalog prices incl.
     *        tax and tax applied after the discount, Magento takes it off the
     *        gross price, whichever price the discount was calculated on.
     * @param float $tax VAT charged on the discounted row.
     * @param float $discountTaxCompensation VAT inside a discount taken off a
     *        gross price; zero when catalog prices exclude tax or tax is
     *        applied before the discount.
     * @param float $weee Fixed product tax charged on the row, ex its own VAT.
     * @param float $weeeTax VAT charged on the fixed product tax. Zero unless
     *        the store has "Apply Tax To FPT" on.
     */
    public function __construct(
        public readonly float $rowTotal,
        public readonly float $discount,
        public readonly float $tax,
        public readonly float $discountTaxCompensation,
        public readonly float $weee = 0.0,
        public readonly float $weeeTax = 0.0,
    ) {
    }

    /**
     * Ex-tax amount actually paid for the row, fixed product tax included: it is
     * a charge on the product, not a tax on the price.
     *
     * @return float
     */
    public function net(): float
    {
        return $this->rowTotal - $this->discount + $this->discountTaxCompensation + $this->weee;
    }

    /**
     * VAT actually paid on the row, including any VAT levied on the fixed
     * product tax: the tax Magento's credit memo books for it.
     *
     * @return float
     */
    public function taxTotal(): float
    {
        return $this->tax + $this->weeeTax;
    }
}
