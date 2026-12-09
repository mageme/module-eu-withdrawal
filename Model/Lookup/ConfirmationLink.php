<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Lookup;

/**
 * When a lookup confirmation link was requested and when it stops working.
 */
final class ConfirmationLink
{
    /**
     * Constructor.
     *
     * @param \DateTimeImmutable $requestedAt
     * @param \DateTimeImmutable $expiresAt
     */
    public function __construct(
        public readonly \DateTimeImmutable $requestedAt,
        public readonly \DateTimeImmutable $expiresAt,
    ) {
    }
}
