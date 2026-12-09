<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Mail;

use MageMe\EUWithdrawal\Api\Email\WithdrawalLinkDetailResolverInterface;
use MageMe\EUWithdrawal\Api\Email\WithdrawalLinkResolverInterface;
use MageMe\EUWithdrawal\Model\Email\WithdrawalLink;
use MageMe\EUWithdrawal\Model\Frontend\HeadlessUrlBuilder;

/**
 * Resolves the "view" CTA URL placed in lifecycle emails (submitted / approved).
 *
 * Registered customers are sent to their order page. Guests have no account, so
 * the order-view and account pages both bounce them to a login they cannot pass;
 * they are instead routed to the withdrawal entry point — the lookup form by
 * default, or the one-click magic link when the Pro `MageMe_EUWithdrawalMagicLink`
 * add-on rebinds `WithdrawalLinkResolverInterface`. A headless Order View URL set for
 * the store view replaces the account holder's order page.
 */
class CustomerViewUrlResolver
{
    /**
     * Constructor.
     *
     * @param WithdrawalLinkResolverInterface $withdrawalLinkResolver
     * @param HeadlessUrlBuilder $headlessUrl
     */
    public function __construct(
        private readonly WithdrawalLinkResolverInterface $withdrawalLinkResolver,
        private readonly HeadlessUrlBuilder $headlessUrl,
    ) {
    }

    /**
     * @param int $orderEntityId Order this email relates to (0 when unknown)
     * @param ?int $customerId Account id on the request; null/0 means a guest order
     * @param ?int $storeId Order store id; null reads the headless setting at default scope
     * @param string $baseUrl Store base URL
     */
    public function resolveForCustomer(
        int $orderEntityId,
        ?int $customerId,
        ?int $storeId,
        string $baseUrl,
    ): string {
        return $this->resolveLinkForCustomer($orderEntityId, $customerId, $storeId, $baseUrl)->url;
    }

    /**
     * The view link together with whether it lands the customer on their own order or request.
     *
     * An account holder always gets a personal page. A guest's link is personal when the
     * withdrawal-link resolver says it carries a one-click token; a resolver that cannot say so
     * is judged by the `?t=TOKEN` query its contract documents.
     *
     * @param int $orderEntityId Order this email relates to (0 when unknown)
     * @param ?int $customerId Account id on the request; null/0 means a guest order
     * @param ?int $storeId Order store id; null reads the headless setting at default scope
     * @param string $baseUrl Store base URL
     * @return WithdrawalLink
     */
    public function resolveLinkForCustomer(
        int $orderEntityId,
        ?int $customerId,
        ?int $storeId,
        string $baseUrl,
    ): WithdrawalLink {
        $base = rtrim($baseUrl, '/');
        $isAccountHolder = ($customerId ?? 0) > 0;
        if ($orderEntityId <= 0) {
            return new WithdrawalLink($base . '/customer/account/', $isAccountHolder);
        }
        if (!$isAccountHolder) {
            if ($this->withdrawalLinkResolver instanceof WithdrawalLinkDetailResolverInterface) {
                return $this->withdrawalLinkResolver->resolveLinkForOrder($orderEntityId, $storeId);
            }
            $url = $this->withdrawalLinkResolver->resolveForOrder($orderEntityId, $storeId);
            return new WithdrawalLink($url, $this->isPersonalView($url, $customerId));
        }
        return new WithdrawalLink(
            $this->headlessUrl->orderViewForOrder((int) $storeId, $orderEntityId)
                ?? $base . '/sales/order/view/order_id/' . $orderEntityId . '/',
            true,
        );
    }

    /**
     * Whether a resolved URL lands the customer on their own request rather than on the lookup form.
     *
     * An account holder always gets a personal page. A guest only does when the link carries the
     * one-click token the Pro tier adds — the resolver contract documents that `?t=TOKEN` query.
     *
     * @param string $resolvedUrl URL previously returned by resolveForCustomer()
     * @param ?int $customerId Account id on the request; null/0 means a guest order
     * @return bool
     */
    public function isPersonalView(string $resolvedUrl, ?int $customerId): bool
    {
        if (($customerId ?? 0) > 0) {
            return true;
        }
        parse_str((string) parse_url($resolvedUrl, PHP_URL_QUERY), $query);
        return ($query['t'] ?? '') !== '';
    }
}
