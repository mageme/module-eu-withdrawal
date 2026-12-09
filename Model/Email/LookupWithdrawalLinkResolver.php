<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Email;

use MageMe\EUWithdrawal\Api\Email\WithdrawalLinkDetailResolverInterface;
use MageMe\EUWithdrawal\Model\Frontend\HeadlessUrlBuilder;
use MageMe\EUWithdrawal\Model\Frontend\RouteResolver;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Default free-tier resolver — returns the storefront lookup-form URL
 * (`/withdraw-contract/`). Customer arrives at the lookup form, types their
 * order # + email, and is routed into the withdrawal SPA from there. When the
 * store view sets a headless Withdrawal Page URL, links there without a token.
 *
 * Overridden by `MageMe_EUWithdrawalMagicLink` Pro module via DI <preference>
 * to a tokenised one-click variant.
 */
class LookupWithdrawalLinkResolver implements WithdrawalLinkDetailResolverInterface
{
    /**
     * Constructor.
     *
     * @param StoreManagerInterface $storeManager
     * @param RouteResolver $routeResolver
     * @param HeadlessUrlBuilder $headlessUrl
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly RouteResolver $routeResolver,
        private readonly HeadlessUrlBuilder $headlessUrl,
    ) {
    }

    /**
     * Resolve for order.
     *
     * @param int $orderEntityId
     * @param ?int $storeId
     * @return string
     */
    public function resolveForOrder(int $orderEntityId, ?int $storeId = null): string
    {
        return $this->resolveLinkForOrder($orderEntityId, $storeId)->url;
    }

    /**
     * Resolve link for order; the lookup form is never personal.
     *
     * @param int $orderEntityId
     * @param ?int $storeId
     * @return WithdrawalLink
     */
    public function resolveLinkForOrder(int $orderEntityId, ?int $storeId = null): WithdrawalLink
    {
        $store = $this->storeManager->getStore($storeId);
        $headless = $this->headlessUrl->withdrawalPageForOrder((int) $store->getId(), $orderEntityId);
        if ($headless !== null) {
            return $headless;
        }
        $base = rtrim(
            (string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $store->isFrontUrlSecure() ?: null),
            '/',
        );
        return new WithdrawalLink(
            $this->routeResolver->rewriteCanonical(
                $base . '/' . RouteResolver::CANONICAL_FRONT_NAME . '/',
                $storeId,
            ),
            false,
        );
    }
}
