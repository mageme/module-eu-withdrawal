<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Api\Email;

use MageMe\EUWithdrawal\Model\Email\WithdrawalLink;

/**
 * A withdrawal-link resolver that also reports whether the link is personal,
 * i.e. carries a one-click token, so emails can label the link without parsing it.
 *
 * Optional: a resolver implementing only `WithdrawalLinkResolverInterface` keeps
 * working, and its link counts as personal when it carries a non-empty `?t=` query.
 */
interface WithdrawalLinkDetailResolverInterface extends WithdrawalLinkResolverInterface
{
    /**
     * Resolve the withdrawal-CTA link for the given order entity id.
     *
     * @param int $orderEntityId
     * @param ?int $storeId Order's store id; falls back to current store when null
     * @return WithdrawalLink
     */
    public function resolveLinkForOrder(int $orderEntityId, ?int $storeId = null): WithdrawalLink;
}
