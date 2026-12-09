<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Api\Lookup;

use MageMe\EUWithdrawal\Model\Lookup\ConfirmationLink;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * Optional email confirmation of the guest order lookup.
 *
 * When it is required, an order number and email that match open nothing by themselves: a link is mailed to the
 * order's address and the order opens only through it. An order of a deleted store view, which every website finds,
 * opens only through the link while any website requires it. The base binds
 * `Model\Lookup\NoGuestLookupConfirmation` (never required); an add-on that issues the links overrides the preference.
 */
interface GuestLookupConfirmationInterface
{
    /**
     * Is the email confirmation step on for the current website?
     *
     * @return bool
     */
    public function isRequired(): bool;

    /**
     * Is the email confirmation step on for at least one website of the installation?
     *
     * @return bool
     */
    public function isRequiredOnAnyWebsite(): bool;

    /**
     * Issue and mail a confirmation link for a matched order. Never throws; over the mail limit it does nothing.
     *
     * @param OrderInterface $order
     * @return void
     */
    public function request(OrderInterface $order): void;

    /**
     * Times of a live link that was issued by the lookup form; null for any other or dead link.
     *
     * @param string $plainToken
     * @return ConfirmationLink|null
     */
    public function linkTimes(string $plainToken): ?ConfirmationLink;
}
