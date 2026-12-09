<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Email;

/**
 * A customer-email link and whether it opens the customer's own order or request
 * (an account page, or a link carrying a one-click token) rather than a lookup form.
 */
class WithdrawalLink
{
    /**
     * @param string $url Absolute URL
     * @param bool $personal True when the link lands on the customer's own order or request
     */
    public function __construct(
        public readonly string $url,
        public readonly bool $personal,
    ) {
    }
}
