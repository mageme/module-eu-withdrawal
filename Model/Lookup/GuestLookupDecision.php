<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Lookup;

use Magento\Sales\Api\Data\OrderInterface;

/**
 * Outcome of a guest order lookup. Only GRANTED carries the order. THROTTLED answers any attempt over the per-IP
 * lookup limit, under either setting; within the limit, CONFIRMATION_REQUESTED is the one answer for every attempt
 * while the email confirmation is required, matched or not.
 */
final class GuestLookupDecision
{
    public const GRANTED = 'granted';
    public const CONFIRMATION_REQUESTED = 'confirmation_requested';
    public const DENIED = 'denied';
    public const THROTTLED = 'throttled';

    /**
     * Constructor.
     *
     * @param string $status One of the constants above.
     * @param OrderInterface|null $order The verified order, set only with GRANTED.
     * @param bool $throttled Set only with THROTTLED: the attempt was over the lookup limit and read no order.
     */
    public function __construct(
        public readonly string $status,
        public readonly ?OrderInterface $order,
        public readonly bool $throttled,
    ) {
    }
}
