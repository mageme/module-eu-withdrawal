<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Customer;

use MageMe\EUWithdrawal\Model\Session as WithdrawalSession;
use MageMe\EUWithdrawal\Api\Lookup\GuestLookupConfirmationInterface;
use MageMe\EUWithdrawal\Api\Token\MagicLinkServiceInterface;
use MageMe\EUWithdrawal\Model\Eligibility\DeadlineReferenceTime;
use MageMe\EUWithdrawal\Model\Lookup\GuestLookupConfirmationRule;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Builds a `CustomerIdentity` from the current request. Sources, in order:
 *   1. logged-in customer session → customerId
 *   2. `?t=TOKEN` magic-link query param → boundOrderEntityId
 *   3. guest session verified-order list (set by the Lookup controller after
 *      a successful email+order_id match) → boundOrderEntityId when the URL
 *      carries a matching `?order_id=<entity_id>` but no `?t=` param; not
 *      while the guest lookup needs email confirmation for that order
 *      (`GuestLookupConfirmationRule`), since then it opens only through the
 *      mailed link
 *
 * A signed-in customer is bound from the session list only to a guest order: their own orders open by customerId,
 * and an order of another account stays closed to them.
 *
 * Every call also binds the deadline reference time: the request time of a live lookup link for its order when a
 * guest, or a signed-in customer after a guest order, comes through one, nothing otherwise.
 */
class CustomerIdentityFactory
{
    /**
     * Constructor.
     *
     * @param CustomerSession $session
     * @param RequestInterface $request
     * @param MagicLinkServiceInterface $magicLinkService
     * @param WithdrawalSession $withdrawalSession
     * @param GuestLookupConfirmationInterface $lookupConfirmation
     * @param DeadlineReferenceTime $deadlineReferenceTime
     * @param GuestLookupConfirmationRule $confirmationRule
     * @param OrderRepositoryInterface $orderRepository
     */
    public function __construct(
        private readonly CustomerSession $session,
        private readonly RequestInterface $request,
        private readonly MagicLinkServiceInterface $magicLinkService,
        private readonly WithdrawalSession $withdrawalSession,
        private readonly GuestLookupConfirmationInterface $lookupConfirmation,
        private readonly DeadlineReferenceTime $deadlineReferenceTime,
        private readonly GuestLookupConfirmationRule $confirmationRule,
        private readonly OrderRepositoryInterface $orderRepository,
    ) {
    }

    /**
     * Create.
     *
     * @return CustomerIdentity
     */
    public function create(): CustomerIdentity
    {
        $this->deadlineReferenceTime->bind(null, null);

        $isLoggedIn = $this->session->isLoggedIn();
        $customerId = $isLoggedIn
            ? (int) $this->session->getCustomerId()
            : null;

        $boundOrderEntityId = null;
        $linkOrderEntityId = null;
        $linkRequestedAt = null;

        $token = (string) $this->request->getParam('t');
        if ($token !== '') {
            $boundOrderEntityId = $this->magicLinkService->resolveOrder($token);
            $link = $boundOrderEntityId !== null && (!$isLoggedIn || $this->isGuestOrder($boundOrderEntityId))
                ? $this->lookupConfirmation->linkTimes($token)
                : null;
            if ($link !== null) {
                $linkOrderEntityId = $boundOrderEntityId;
                $linkRequestedAt = $link->requestedAt;
            }
        }

        // Fallback: guest previously verified this order via the Lookup flow
        // in the same session. Keeps the Cancel button visible after a
        // refresh that strips the `?t=` param.
        if ($boundOrderEntityId === null) {
            $queryOrderId = trim((string) $this->request->getParam('order_id', ''));
            if ($queryOrderId !== '' && ctype_digit($queryOrderId)) {
                $entityId = (int) $queryOrderId;
                if ($this->withdrawalSession->isOrderVerified($entityId)
                    && !$this->confirmationRule->appliesToVerifiedOrder($entityId)
                    && (!$isLoggedIn || $this->isGuestOrder($entityId))
                ) {
                    $boundOrderEntityId = $entityId;
                }
            }
        }

        $this->deadlineReferenceTime->bind($linkOrderEntityId, $linkRequestedAt);

        return new CustomerIdentity($customerId, $boundOrderEntityId);
    }

    /**
     * Who a withdrawal sent from the current request is filed by.
     *
     * A signed-in customer files under the account, except for a guest order they verified or opened by its link:
     * that one is filed as its guest, under the order's name and email.
     *
     * @return CustomerIdentity
     */
    public function createForFiling(): CustomerIdentity
    {
        $identity = $this->create();
        if (!$identity->isLoggedIn()) {
            return $identity;
        }
        if ($identity->boundOrderEntityId !== null && $this->isGuestOrder($identity->boundOrderEntityId)) {
            return new CustomerIdentity(null, $identity->boundOrderEntityId);
        }
        return new CustomerIdentity($identity->customerId, null);
    }

    /**
     * Whether the order was placed without an account. An order that cannot be read counts as not.
     *
     * @param int $orderEntityId
     * @return bool
     */
    private function isGuestOrder(int $orderEntityId): bool
    {
        try {
            return (int) $this->orderRepository->get($orderEntityId)->getCustomerId() === 0;
        } catch (LocalizedException) {
            return false;
        }
    }
}
