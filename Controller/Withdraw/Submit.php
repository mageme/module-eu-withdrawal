<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Controller\Withdraw;

use MageMe\EUWithdrawal\Api\PublicRefusalInterface;
use MageMe\EUWithdrawal\Model\Customer\CustomerIdentity;
use MageMe\EUWithdrawal\Model\Customer\CustomerIdentityFactory;
use MageMe\EUWithdrawal\Model\Eligibility\DeadlineReferenceTime;
use MageMe\EUWithdrawal\Model\Request\StatementIdentityResolver;
use MageMe\EUWithdrawal\Model\Request\SubmissionInputNormalizer;
use MageMe\EUWithdrawal\Model\Request\SubmitCommand;
use MageMe\EUWithdrawal\Model\Request\SubmitOutcome;
use MageMe\EUWithdrawal\Model\Request\WithdrawalSubmissionService;
use MageMe\EUWithdrawal\Model\Security\ClientIp;
use MageMe\EUWithdrawal\Model\Security\ResponseTimer;
use MageMe\EUWithdrawal\Model\Security\UniformResponse;
use MageMe\EUWithdrawal\Model\Session as WithdrawalSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Locale\ResolverInterface as LocaleResolverInterface;
use Magento\Framework\Message\ManagerInterface as MessageManager;
use Psr\Log\LoggerInterface;

class Submit implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /**
     * Constructor.
     *
     * @param RequestInterface $request
     * @param RedirectFactory $redirectFactory
     * @param MessageManager $messageManager
     * @param WithdrawalSubmissionService $submissionService
     * @param SubmissionInputNormalizer $normalizer
     * @param CustomerSession $customerSession
     * @param WithdrawalSession $withdrawalSession
     * @param LocaleResolverInterface $localeResolver
     * @param ResponseTimer $responseTimer
     * @param StatementIdentityResolver $statementIdentity
     * @param ClientIp $clientIp
     * @param LoggerInterface $logger
     * @param CustomerIdentityFactory $identityFactory
     * @param DeadlineReferenceTime $deadlineReferenceTime
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RedirectFactory $redirectFactory,
        private readonly MessageManager $messageManager,
        private readonly WithdrawalSubmissionService $submissionService,
        private readonly SubmissionInputNormalizer $normalizer,
        private readonly CustomerSession $customerSession,
        private readonly WithdrawalSession $withdrawalSession,
        private readonly LocaleResolverInterface $localeResolver,
        private readonly ResponseTimer $responseTimer,
        private readonly StatementIdentityResolver $statementIdentity,
        private readonly ClientIp $clientIp,
        private readonly LoggerInterface $logger,
        private readonly CustomerIdentityFactory $identityFactory,
        private readonly DeadlineReferenceTime $deadlineReferenceTime,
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

        // A guest files only for the order a magic-link token or the Lookup session verified.
        if ($this->customerSession->isLoggedIn()) {
            // A signed-in customer never files with the reference time of a guest's lookup link.
            $this->deadlineReferenceTime->bind(null, null);
            $identity = new CustomerIdentity((int) $this->customerSession->getCustomerId(), null);
        } else {
            $identity = $this->identityFactory->create();
        }
        if (!$identity->isLoggedIn() && $identity->boundOrderEntityId === null) {
            return $this->uniformAnswer($redirect);
        }
        $name = trim((string) $this->request->getPost('name'));
        $orderId = trim((string) $this->request->getPost('order_id'));
        $email = trim((string) $this->request->getPost('email'));
        if ($this->customerSession->isLoggedIn()) {
            // A signed-in customer withdraws under the account, whatever the form posted.
            ['name' => $name, 'email' => $email] = $this->statementIdentity->resolve(null);
        }

        if ($name === '' || $orderId === '' || $email === '') {
            $this->messageManager->addErrorMessage(__('Please fill in all required fields.'));
            $this->responseTimer->pad(200);
            return $redirect->setPath('withdraw-contract');
        }

        $items = $this->normalizer->items($this->selectedItems());
        $hasItemSelector = $this->request->getPost('items_selected') !== null
            || $this->request->getPost('items') !== null;

        // The per-item seal declaration is forwarded to RequestCreator, which performs the
        // authoritative line-wide exclusion (Art. 16(e)/(i)). The notice below is a
        // display-only hint; it does not mutate $items.
        $rawSeal = $this->request->getPost('item_seal_opened');
        $sealAnswers = is_array($rawSeal) ? $this->normalizer->sealAnswers($rawSeal) : [];
        $openedInSelection = [];
        foreach ($sealAnswers as $oid => $opened) {
            if ($opened && isset($items[$oid])) {
                $openedInSelection[$oid] = true;
            }
        }
        if ($openedInSelection !== []) {
            $this->messageManager->addNoticeMessage(
                __('%1 item(s) were excluded from the withdrawal because the seal is broken (Art. 16(e)/(i) Directive 2011/83/EU).', count($openedInSelection))
            );
        }

        if ($hasItemSelector && $items === []) {
            $this->messageManager->addErrorMessage(__('Please select at least one item to withdraw.'));
            $this->responseTimer->pad(200);
            return $redirect->setPath('withdraw-contract');
        }

        $command = new SubmitCommand(
            orderNumber: $orderId,
            email: $email,
            name: $name,
            items: $items,
            itemReasons: $this->postedItemReasons(array_keys($items)),
            sealAnswers: $sealAnswers,
            identity: $identity,
            ip: $this->clientIp->get(),
            userAgent: (string) $this->request->getServer('HTTP_USER_AGENT'),
            locale: (string) $this->localeResolver->getLocale(),
            referrerHost: $this->resolveReferrerHost(),
        );

        try {
            $outcome = $this->submissionService->submit($command);
        } catch (NoSuchEntityException) {
            $this->messageManager->addErrorMessage(__('We could not process your request. Please try again.'));
            $this->responseTimer->pad(200);
            return $redirect->setPath('withdraw-contract');
        } catch (LocalizedException $e) {
            if ($e instanceof PublicRefusalInterface) {
                $this->messageManager->addErrorMessage($e->getMessage());
            } else {
                $this->logger->error('EUWithdrawal Submit failed: ' . $e->getMessage(), [
                    'exception' => $e,
                    'order_number' => $command->orderNumber,
                    'customer_id' => $command->identity->customerId,
                    'bound_order_id' => $command->identity->boundOrderEntityId,
                ]);
                $this->messageManager->addErrorMessage(__('We could not process your request. Please try again.'));
            }
            $this->responseTimer->pad(200);
            return $redirect->setPath('withdraw-contract');
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('We could not process your request. Please try again.'));
            $this->responseTimer->pad(200);
            return $redirect->setPath('withdraw-contract');
        }

        if ($outcome->status === SubmitOutcome::STATUS_THROTTLED || $outcome->status === SubmitOutcome::STATUS_REFUSED) {
            $this->messageManager->addErrorMessage((string) $outcome->message);
            $this->responseTimer->pad(200);
            return $redirect->setPath('withdraw-contract');
        }

        if ($outcome->status !== SubmitOutcome::STATUS_ACCEPTED) {
            return $this->uniformAnswer($redirect);
        }
        try {
            $this->withdrawalSession->setLastWithdrawalRequestId((int) $outcome->requestId);
        } catch (\Throwable $e) {
            $this->logger->warning(
                'EUWithdrawal Submit: session write for request ' . $outcome->requestId . ' failed: ' . $e->getMessage(),
            );
        }
        return $this->redirectTo($redirect, UniformResponse::redirect('withdraw-contract/withdraw/success'));
    }

    /**
     * The answer of an order or email that does not match, with the timing of a failed lookup.
     *
     * @param Redirect $redirect
     * @return ResultInterface
     */
    private function uniformAnswer(Redirect $redirect): ResultInterface
    {
        return $this->redirectTo($redirect, UniformResponse::uniform());
    }

    private function redirectTo(Redirect $redirect, UniformResponse $response): ResultInterface
    {
        $params = $response->queryParams();
        $this->responseTimer->pad(200);
        return $redirect->setPath(
            $response->redirectPath(),
            $params === [] ? [] : ['_query' => $params],
        );
    }

    private function resolveReferrerHost(): ?string
    {
        $referer = (string) $this->request->getServer('HTTP_REFERER', '');
        if ($referer === '') {
            return null;
        }
        $host = parse_url($referer, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? $host : null;
    }

    /**
     * The posted items[oid]=qty. When the item selector also posted items_selected[oid], a line
     * counts only if it is ticked there (an unticked checkbox omits its qty anyway; this guards
     * against qty injection for unticked lines). Without items_selected, items[] is authoritative.
     *
     * @return array<mixed> order_item_id => qty, not yet normalized
     */
    private function selectedItems(): array
    {
        $rawItems = $this->request->getPost('items');
        if (!is_array($rawItems)) {
            return [];
        }
        $selected = $this->request->getPost('items_selected');
        if (!is_array($selected)) {
            return $rawItems;
        }
        return array_intersect_key($rawItems, $selected);
    }

    /**
     * The posted item_reason_code[oid] / item_reason_text[oid] pairs of the selected lines,
     * in the {code, text} shape SubmissionInputNormalizer reads.
     *
     * @param int[] $selectedOids
     * @return array<int, array{code: mixed, text: mixed}>
     */
    private function postedItemReasons(array $selectedOids): array
    {
        $codes = $this->request->getPost('item_reason_code');
        $texts = $this->request->getPost('item_reason_text');
        $out = [];
        foreach ($selectedOids as $oid) {
            $out[$oid] = [
                'code' => is_array($codes) ? ($codes[$oid] ?? null) : null,
                'text' => is_array($texts) ? ($texts[$oid] ?? null) : null,
            ];
        }
        return $out;
    }

    /**
     * Create csrf validation exception.
     *
     * @param RequestInterface $request
     * @return ?InvalidRequestException
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Validate for csrf.
     *
     * @param RequestInterface $request
     * @return ?bool
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return null;
    }
}
