<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Controller\Withdraw;

use MageMe\EUWithdrawal\Api\Token\MagicLinkServiceInterface;
use MageMe\EUWithdrawal\Model\Lookup\GuestLookupDecision;
use MageMe\EUWithdrawal\Model\Lookup\GuestOrderLookupService;
use MageMe\EUWithdrawal\Model\Security\ResponseTimer;
use MageMe\EUWithdrawal\Model\Session as WithdrawalSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * Step 1a guest-lookup handler. Verifies that (order_id, email) actually
 * belong together before forwarding the guest to step 2. Pads every checked
 * attempt so success and failure take the same time (anti-enumeration:
 * an attacker probing the endpoint can't tell whether an email-order pair
 * matches). On mismatch we redirect back to step 1a with `?lookup=fail`
 * so the template can surface a single, deliberately-vague banner.
 * An attempt over the per-IP limit is refused before any order is read and goes to `?lookup=throttled` at once; its
 * own message tells the visitor to wait, under any setting.
 * A matching order outside the withdrawal scope gets the same padded
 * `?lookup=fail` as a mismatch (or, where the confirmation applies, the same
 * `?lookup=sent` as every other attempt), so the answer never confirms that
 * an order number and an email belong together. An order of another account gets it too when the visitor is signed in.
 * While the email confirmation is required, every attempt within the limit, matched or not,
 * goes to `?lookup=sent` with no order, token or session mark: the order
 * opens only through the link mailed to its address. On a website that does
 * not require it, the same holds for a number of an order of a deleted store
 * view while any website requires it.
 */
class Lookup implements HttpPostActionInterface
{
    /**
     * Constructor.
     *
     * @param HttpRequest $request
     * @param RedirectFactory $redirectFactory
     * @param GuestOrderLookupService $guestOrderLookup
     * @param ResponseTimer $responseTimer
     * @param MagicLinkServiceInterface $magicLinkService
     * @param WithdrawalSession $withdrawalSession
     * @param CustomerSession $customerSession
     */
    public function __construct(
        private readonly HttpRequest $request,
        private readonly RedirectFactory $redirectFactory,
        private readonly GuestOrderLookupService $guestOrderLookup,
        private readonly ResponseTimer $responseTimer,
        private readonly MagicLinkServiceInterface $magicLinkService,
        private readonly WithdrawalSession $withdrawalSession,
        private readonly CustomerSession $customerSession,
    ) {
    }

    /**
     * Execute.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $this->responseTimer->start();
        $redirect = $this->redirectFactory->create();

        $orderId = trim((string) $this->request->getPost('order_id', ''));
        $email = trim((string) $this->request->getPost('email', ''));

        if ($orderId === '' || $email === '') {
            $this->responseTimer->pad(200);
            return $redirect->setPath('withdraw-contract');
        }

        $decision = $this->guestOrderLookup->decide($orderId, $email);

        if ($decision->status === GuestLookupDecision::THROTTLED) {
            return $redirect->setPath('withdraw-contract', ['_query' => ['lookup' => 'throttled']]);
        }

        $this->responseTimer->pad(200);

        if ($decision->status === GuestLookupDecision::CONFIRMATION_REQUESTED) {
            return $redirect->setPath('withdraw-contract', ['_query' => ['lookup' => 'sent']]);
        }

        $order = $decision->order;
        if ($decision->status === GuestLookupDecision::GRANTED && $order !== null && !$this->isOfAnotherAccount($order)) {
            // Mark the order verified in the guest session. The Pro
            // MagicLinkService also issues a ?t= URL token here (Pro, 30-day default) so
            // the binding survives browser-tab loss; the base module NoOp
            // returns an empty string and the session-only fallback in
            // CustomerIdentityFactory handles subsequent loads.
            $orderEntityId = (int) $order->getEntityId();
            $token = $this->magicLinkService->issueOrReuseForOrder($orderEntityId);
            $this->withdrawalSession->markOrderVerified($orderEntityId);
            // URL carries entity_id (Magento sales/order convention) — keeps
            // BraintreeAdapter::StoreConfigResolver::getStoreId() happy when it
            // reads ?order_id= on every storefront page.
            $query = ['order_id' => $orderEntityId];
            if ($token !== '') {
                $query['t'] = $token;
            }
            return $redirect->setPath('withdraw-contract', ['_query' => $query]);
        }

        return $redirect->setPath(
            'withdraw-contract',
            ['_query' => ['lookup' => 'fail']],
        );
    }

    /**
     * Whether the visitor is signed in and the order belongs to a different account.
     *
     * @param OrderInterface $order
     * @return bool
     */
    private function isOfAnotherAccount(OrderInterface $order): bool
    {
        $orderCustomerId = (int) $order->getCustomerId();
        return $orderCustomerId !== 0
            && $this->customerSession->isLoggedIn()
            && $orderCustomerId !== (int) $this->customerSession->getCustomerId();
    }
}
