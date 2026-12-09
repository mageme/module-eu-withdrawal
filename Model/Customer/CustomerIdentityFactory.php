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
 * Every call also binds the deadline reference time: the request time of a live lookup link for its order when a
 * guest comes through one, nothing otherwise.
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
     */
    public function __construct(
        private readonly CustomerSession $session,
        private readonly RequestInterface $request,
        private readonly MagicLinkServiceInterface $magicLinkService,
        private readonly WithdrawalSession $withdrawalSession,
        private readonly GuestLookupConfirmationInterface $lookupConfirmation,
        private readonly DeadlineReferenceTime $deadlineReferenceTime,
        private readonly GuestLookupConfirmationRule $confirmationRule,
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
            $link = $boundOrderEntityId !== null && !$isLoggedIn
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
                ) {
                    $boundOrderEntityId = $entityId;
                }
            }
        }

        $this->deadlineReferenceTime->bind($linkOrderEntityId, $linkRequestedAt);

        return new CustomerIdentity($customerId, $boundOrderEntityId);
    }
}
