<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Security;

use MageMe\EUWithdrawal\Model\Config;
use Magento\Framework\Event\ManagerInterface as EventManager;

/**
 * Per-IP rate limit for the guest order-lookup endpoint. Caps brute-force
 * enumeration of the (order #, email) oracle on top of the constant-time
 * response padding. Keyed in its own `|lookup|` bucket so it never shares the
 * stricter request-creation counter; throttled hits are audited via the same
 * anti-enumeration event the create pipeline emits.
 */
class LookupRateLimitGuard
{
    /**
     * Constructor.
     *
     * @param RateLimiter $rateLimiter
     * @param ClientIp $clientIp
     * @param Config $config
     * @param EventManager $eventManager
     */
    public function __construct(
        private readonly RateLimiter $rateLimiter,
        private readonly ClientIp $clientIp,
        private readonly Config $config,
        private readonly EventManager $eventManager,
    ) {
    }

    /**
     * Whether the current client IP is still within its lookup attempt budget.
     *
     * @return bool
     */
    public function allow(): bool
    {
        $ip = $this->clientIp->get();
        $ipHash = hash('sha256', $this->bucketOf($ip) . '|lookup|' . $this->config->getIpHashSalt());

        if ($this->rateLimiter->allow($ipHash)) {
            return true;
        }

        $this->eventManager->dispatch(
            'mageme_eu_withdrawal_anti_enumeration_throttled',
            [
                'endpoint'       => 'withdrawal_lookup',
                'ip'             => $ipHash,
                'attempts'       => $this->rateLimiter->getBudget(),
                'window_seconds' => $this->rateLimiter->getWindowSeconds(),
            ],
        );
        return false;
    }

    /**
     * Counting key of an address. One IPv6 subscriber usually holds a whole /64,
     * so an IPv6 address counts as its /64; an IPv4-mapped IPv6 address counts as
     * the IPv4 address it carries. IPv4 and anything that is not IPv6 count as given.
     *
     * @param string $ip
     * @return string
     */
    private function bucketOf(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }
        $packed = inet_pton($ip);
        if ($packed === false) {
            return $ip;
        }
        if (substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return (string) inet_ntop(substr($packed, 12));
        }
        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
