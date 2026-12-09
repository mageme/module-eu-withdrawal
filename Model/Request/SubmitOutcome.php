<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Request;

/**
 * Result of WithdrawalSubmissionService::submit(). Amounts are numbers as strings with two decimals,
 * in the order currency.
 */
class SubmitOutcome
{
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_UNIFORM_FAILURE = 'uniform_failure';
    public const STATUS_THROTTLED = 'throttled';
    public const STATUS_REFUSED = 'refused';

    /**
     * @param list<array{name: string, qty: int, price: string}> $items
     * @param ?int $orderEntityId Entity id of the order an accepted request was filed against.
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $message = null,
        public readonly ?int $requestId = null,
        public readonly ?string $incrementId = null,
        public readonly ?string $customerEmail = null,
        public readonly ?string $totalRefund = null,
        public readonly ?string $currency = null,
        public readonly array $items = [],
        public readonly ?int $orderEntityId = null,
    ) {
    }

    /**
     * The same answer for every failure a visitor could use to probe orders or emails.
     */
    public static function uniformFailure(): self
    {
        return new self(self::STATUS_UNIFORM_FAILURE, (string) __('We could not find a matching order for that email.'));
    }

    public static function throttled(string $message): self
    {
        return new self(self::STATUS_THROTTLED, $message);
    }

    public static function refused(string $message): self
    {
        return new self(self::STATUS_REFUSED, $message);
    }
}
