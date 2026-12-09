<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Controller\Withdraw;

use MageMe\EUWithdrawal\Model\Customer\CustomerIdentityFactory;
use MageMe\EUWithdrawal\Model\Request\Exception\RequestNotCancellableException;
use MageMe\EUWithdrawal\Model\Request\RequestCancellationService;
use MageMe\EUWithdrawal\Model\Security\ClientIp;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface as HttpRequest;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface as MessageManager;

/**
 * POST /withdraw-contract/withdraw/cancel/
 *
 * Cancels a withdrawal request that the caller is entitled to cancel.
 * Auth is session-based (logged-in customer) OR magic-link-token-based
 * (anonymous visitor following a magic-link). The only cancellable source
 * status is `submitted`; anything else gets a generic info redirect.
 * Ownership failure returns the same "not found"-shaped redirect as any
 * other failure — no state is leaked.
 */
class Cancel implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /**
     * Constructor.
     *
     * @param HttpRequest $request
     * @param RedirectFactory $redirectFactory
     * @param MessageManager $messageManager
     * @param CustomerIdentityFactory $identityFactory
     * @param RequestCancellationService $cancellation
     * @param ClientIp $clientIp
     */
    public function __construct(
        private readonly HttpRequest $request,
        private readonly RedirectFactory $redirectFactory,
        private readonly MessageManager $messageManager,
        private readonly CustomerIdentityFactory $identityFactory,
        private readonly RequestCancellationService $cancellation,
        private readonly ClientIp $clientIp,
    ) {
    }

    /**
     * Execute.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $redirect = $this->redirectFactory->create();
        $requestId = (int) $this->request->getPost('request_id');
        $token = (string) $this->request->getParam('t');
        $redirectParams = [];
        if ($token !== '') {
            $redirectParams['_query'] = ['t' => $token];
        }
        // Optional return path — when the cancel was triggered from the
        // customer order-view section, the form posts the page's path so the
        // redirect lands the customer back on the order view rather than the
        // generic /withdraw-contract index.
        $rawReturnUrl = trim((string) $this->request->getPost('return_url', ''));
        $sameHostReturnUrl = $this->resolveSafeReturnUrl($rawReturnUrl);

        $who = $this->identityFactory->create();

        try {
            $cancelled = $this->cancellation->cancelByCustomer(
                $requestId,
                $who,
                $this->clientIp->get(),
                (string) $this->request->getServer('HTTP_USER_AGENT'),
            );
        } catch (NoSuchEntityException) {
            $this->messageManager->addErrorMessage(__('Withdrawal not found.'));
            return $redirect->setPath('withdraw-contract', $redirectParams);
        } catch (RequestNotCancellableException $e) {
            $this->messageManager->addNoticeMessage(
                __('This withdrawal can no longer be cancelled online. Contact us if you need help.'),
            );
            return $this->redirectToIndex($redirect, $e->getOrderEntityId(), $redirectParams);
        }

        $this->messageManager->addSuccessMessage(
            __('Withdrawal #%1 cancelled.', $cancelled->getIncrementId() ?? (string) $requestId),
        );
        if ($sameHostReturnUrl !== null) {
            return $redirect->setUrl($sameHostReturnUrl);
        }
        return $this->redirectToIndex($redirect, (int) $cancelled->getOrderId(), $redirectParams);
    }

    /**
     * Accept the return URL only as a path on this shop: one leading `/` not followed by `/` or `\`, no backslash and
     * no control character anywhere. Anything else (another host, a scheme, a protocol-relative value) is dropped and
     * the default redirect applies.
     */
    private function resolveSafeReturnUrl(string $rawReturnUrl): ?string
    {
        return preg_match('#^/(?![/\\\\])[^\x00-\x1f\x7f\\\\]*$#D', $rawReturnUrl) === 1 ? $rawReturnUrl : null;
    }

    /**
     * Redirect to index.
     *
     * @param \Magento\Framework\Controller\Result\Redirect $redirect
     * @param ?int $orderEntityId
     * @param array $baseParams
     * @return ResultInterface
     */
    private function redirectToIndex(
        \Magento\Framework\Controller\Result\Redirect $redirect,
        ?int $orderEntityId,
        array $baseParams,
    ): ResultInterface {
        $params = $baseParams;
        if ($orderEntityId) {
            $params['_query'] = array_merge($params['_query'] ?? [], ['order_id' => $orderEntityId]);
        }
        return $redirect->setPath('withdraw-contract', $params);
    }

    /**
     * Create csrf validation exception.
     *
     * @param HttpRequest $request
     * @return ?InvalidRequestException
     */
    public function createCsrfValidationException(HttpRequest $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Validate for csrf.
     *
     * @param HttpRequest $request
     * @return ?bool
     */
    public function validateForCsrf(HttpRequest $request): ?bool
    {
        return null; // Magento form_key default applies
    }
}
