<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Frontend\Dto;

/**
 * One row of the logged-in customer's order picker.
 */
class EligibleOrderSummary
{
    /**
     * @param int $orderEntityId
     * @param string $orderNumber
     * @param string $placedAt Order creation time, UTC, as stored.
     * @param ?string $deliveredAt Delivery time, UTC, as stored; null while awaiting delivery.
     * @param float $grandTotal In the order currency.
     * @param string $currency Order currency code.
     * @param int $itemCount Lines the customer bought (configurable children not counted twice).
     * @param list<string> $thumbnails Image URL of each of the first three lines, '' for a line without an image.
     */
    public function __construct(
        public readonly int $orderEntityId,
        public readonly string $orderNumber,
        public readonly string $placedAt,
        public readonly ?string $deliveredAt,
        public readonly float $grandTotal,
        public readonly string $currency,
        public readonly int $itemCount,
        public readonly array $thumbnails,
    ) {
    }
}
