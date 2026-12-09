<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Lookup;

use MageMe\EUWithdrawal\Api\Lookup\GuestLookupConfirmationInterface;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * Default: the guest lookup needs no email confirmation, so a matching order number and email open the order.
 */
class NoGuestLookupConfirmation implements GuestLookupConfirmationInterface
{
    /**
     * @inheritDoc
     */
    public function isRequired(): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function isRequiredOnAnyWebsite(): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function request(OrderInterface $order): void
    {
    }

    /**
     * @inheritDoc
     */
    public function linkTimes(string $plainToken): ?ConfirmationLink
    {
        return null;
    }
}
