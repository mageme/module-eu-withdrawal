<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Security;

use MageMe\Core\Helper\NetworkHelper;

/**
 * The visitor's IP address for storefront rate limits and evidence records.
 *
 * Resolved by MageMe Core with the Proxy Provider and Trusted Proxies of EU Withdrawal (Developer › Network); while
 * EU Withdrawal has no setting of its own, the shared MageMe settings apply.
 */
class ClientIp
{
    public const XML_PATH_TRUSTED_PROXIES = 'mageme_eu_withdrawal/general/trusted_proxies';
    public const XML_PATH_PROXY_PROVIDER  = 'mageme_eu_withdrawal/general/proxy_provider';

    /**
     * Constructor.
     *
     * @param NetworkHelper $networkHelper
     */
    public function __construct(
        private readonly NetworkHelper $networkHelper,
    ) {
    }

    /**
     * Resolve the visitor IP of the current request; empty string when unknown.
     *
     * @return string
     */
    public function get(): string
    {
        return $this->networkHelper->getRealIp(self::XML_PATH_TRUSTED_PROXIES, self::XML_PATH_PROXY_PROVIDER);
    }
}
