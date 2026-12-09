<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Plugin\Sales;

use MageMe\EUWithdrawal\Model\Refund\CreditmemoFormBinding;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Controller\Adminhtml\Order\Creditmemo\NewAction;

/**
 * Core builds the New Credit Memo form's memo without catching its own refusals (e.g. a shipping amount above what
 * is left to refund), so the admin would get an error page. For a form opened for a withdrawal request the admin
 * goes back to that request with core's reason instead; any other memo form keeps core's behaviour.
 */
class ExplainRefusedCreditmemoForm
{
    /**
     * Constructor.
     *
     * @param CreditmemoFormBinding $binding
     * @param ManagerInterface $messageManager
     * @param RedirectFactory $redirectFactory
     */
    public function __construct(
        private readonly CreditmemoFormBinding $binding,
        private readonly ManagerInterface $messageManager,
        private readonly RedirectFactory $redirectFactory,
    ) {
    }

    /**
     * Around execute.
     *
     * Core's action declares no return type, so whatever another plugin answers (a result or a response) passes
     * through.
     *
     * @param NewAction $subject
     * @param callable $proceed
     * @return ResultInterface|ResponseInterface
     * @throws LocalizedException when core refuses a form opened for no withdrawal request
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundExecute(NewAction $subject, callable $proceed)
    {
        $requestId = $this->binding->requestId();
        if ($requestId === 0) {
            return $proceed();
        }

        try {
            return $proceed();
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage(
                (string) __('The credit memo for this withdrawal request could not be opened: %1', $e->getMessage()),
            );
            return $this->redirectFactory->create()
                ->setPath('mageme_eu_withdrawal/request/edit', ['request_id' => $requestId]);
        }
    }
}
