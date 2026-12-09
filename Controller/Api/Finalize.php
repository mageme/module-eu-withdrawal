<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Controller\Api;

use MageMe\EUWithdrawal\Api\PublicRefusalInterface;
use MageMe\EUWithdrawal\Model\Customer\CustomerIdentity;
use MageMe\EUWithdrawal\Model\Customer\CustomerIdentityFactory;
use MageMe\EUWithdrawal\Model\Eligibility\DeadlineReferenceTime;
use MageMe\EUWithdrawal\Model\Request\SubmissionInputNormalizer;
use MageMe\EUWithdrawal\Model\Request\SubmitCommand;
use MageMe\EUWithdrawal\Model\Request\SubmitOutcome;
use MageMe\EUWithdrawal\Model\Request\WithdrawalSubmissionService;
use MageMe\EUWithdrawal\Model\Security\ClientIp;
use MageMe\EUWithdrawal\Model\Security\ResponseTimer;
use MageMe\EUWithdrawal\Model\Session as WithdrawalSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface as HttpRequestInterface;
use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\Locale\ResolverInterface as LocaleResolverInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * JSON endpoint for the SPA flow. Reads a POST (JSON or form-encoded) with
 * `{orderId, items:{id:qty}, reason?, email?, name?}` and creates a
 * withdrawal request via the same RequestCreator path as the legacy Submit
 * controller. Replies with a structured JSON payload the JS app renders as
 * panel 4.
 *
 * CSRF: form_key accepted from header `X-Magento-Form-Key` OR from body key
 * `form_key` / `formKey`. Validated via Magento's FormKey validator.
 *
 * The body is read once for both. A body over MAX_BODY_BYTES, of any content type, is refused before it is read or its
 * parsed POST data is used, and lists over the limits of the REST API (MAX_LIST_ENTRIES each, MAX_LIST_VALUES counted
 * recursively across them) are refused; both get the answer of a payload without an order, wherever the form key
 * was sent.
 */
class Finalize implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public const MAX_BODY_BYTES = 1048576;
    public const MAX_LIST_ENTRIES = 250;
    public const MAX_LIST_VALUES = 2500;

    private const LISTS = ['items', 'itemReasons', 'itemSeal', 'item_seal_opened'];

    /**
     * @var array<string, mixed>|null the body as read; null when refused
     */
    private ?array $payload = null;

    private bool $payloadRead = false;

    /**
     * Constructor.
     *
     * @param HttpRequestInterface $request
     * @param JsonFactory $jsonFactory
     * @param WithdrawalSubmissionService $submissionService
     * @param SubmissionInputNormalizer $normalizer
     * @param CustomerSession $customerSession
     * @param StoreManagerInterface $storeManager
     * @param ResponseTimer $responseTimer
     * @param FormKeyValidator $formKeyValidator
     * @param PriceCurrencyInterface $priceCurrency
     * @param UrlInterface $urlBuilder
     * @param LoggerInterface $logger
     * @param CustomerIdentityFactory $identityFactory
     * @param WithdrawalSession $withdrawalSession
     * @param LocaleResolverInterface $localeResolver
     * @param ClientIp $clientIp
     * @param DeadlineReferenceTime $deadlineReferenceTime
     */
    public function __construct(
        private readonly HttpRequestInterface $request,
        private readonly JsonFactory $jsonFactory,
        private readonly WithdrawalSubmissionService $submissionService,
        private readonly SubmissionInputNormalizer $normalizer,
        private readonly CustomerSession $customerSession,
        private readonly StoreManagerInterface $storeManager,
        private readonly ResponseTimer $responseTimer,
        private readonly FormKeyValidator $formKeyValidator,
        private readonly PriceCurrencyInterface $priceCurrency,
        private readonly UrlInterface $urlBuilder,
        private readonly LoggerInterface $logger,
        private readonly CustomerIdentityFactory $identityFactory,
        private readonly WithdrawalSession $withdrawalSession,
        private readonly LocaleResolverInterface $localeResolver,
        private readonly ClientIp $clientIp,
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
        $result = $this->jsonFactory->create();
        $payload = $this->readPayload();
        if ($payload === null) {
            return $this->uniformFail($result);
        }

        $orderIncrementId = trim((string) ($payload['orderId'] ?? $payload['order_id'] ?? ''));

        // A signed-in customer files under the account; a guest files only for the order a magic-link
        // token or the Lookup session verified, whatever email and name the JS payload carried.
        if ($this->customerSession->isLoggedIn()) {
            // A signed-in customer never files with the reference time of a guest's lookup link.
            $this->deadlineReferenceTime->bind(null, null);
            $identity = new CustomerIdentity((int) $this->customerSession->getCustomerId(), null);
        } else {
            $identity = $this->identityFactory->create();
        }
        if (!$identity->isLoggedIn() && $identity->boundOrderEntityId === null) {
            return $this->uniformFail($result);
        }

        $command = new SubmitCommand(
            orderNumber: $orderIncrementId,
            email: trim((string) ($payload['email'] ?? '')),
            name: trim((string) ($payload['name'] ?? '')),
            items: is_array($payload['items'] ?? null) ? $payload['items'] : [],
            itemReasons: is_array($payload['itemReasons'] ?? null) ? $payload['itemReasons'] : [],
            sealAnswers: $this->parseSealAnswers($payload),
            identity: $identity,
            ip: $this->clientIp->get(),
            userAgent: (string) $this->request->getServer('HTTP_USER_AGENT', ''),
            locale: (string) $this->localeResolver->getLocale(),
            referrerHost: $this->resolveReferrerHost(),
        );

        try {
            $outcome = $this->submissionService->submit($command);
        } catch (NoSuchEntityException $e) {
            $this->logger->error('EUWithdrawal Finalize API failed: ' . $e->getMessage());
            return $this->fail($result, (string) __('We could not process your request. Please try again.'));
        } catch (LocalizedException $e) {
            if ($e instanceof PublicRefusalInterface) {
                $this->logger->warning('EUWithdrawal Finalize API refused: ' . $e->getMessage());
                return $this->fail($result, $e->getMessage());
            }
            $this->logger->error('EUWithdrawal Finalize API failed: ' . $e->getMessage(), [
                'exception' => $e,
                'order_number' => $command->orderNumber,
                'customer_id' => $identity->customerId,
                'bound_order_id' => $identity->boundOrderEntityId,
            ]);
            return $this->fail($result, (string) __('We could not process your request. Please try again.'));
        } catch (\Throwable $e) {
            $this->logger->error('EUWithdrawal Finalize API failed: ' . $e->getMessage());
            return $this->fail($result, (string) __('We could not process your request. Please try again.'));
        }

        switch ($outcome->status) {
            case SubmitOutcome::STATUS_ACCEPTED:
                $this->rememberRequest((int) $outcome->requestId);
                return $this->success($result, $outcome);
            case SubmitOutcome::STATUS_THROTTLED:
                return $this->fail($result, (string) $outcome->message);
            case SubmitOutcome::STATUS_REFUSED:
                return $this->fail($result, (string) __('Some items are no longer eligible. Please reload and try again.'));
            default:
                return $this->uniformFail($result);
        }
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
     * Success.
     *
     * @param JsonResult $result
     * @param SubmitOutcome $outcome
     * @return JsonResult
     */
    private function success(JsonResult $result, SubmitOutcome $outcome): JsonResult
    {
        $currency = (string) $outcome->currency;
        $items = [];
        foreach ($outcome->items as $line) {
            $items[] = [
                'name' => $line['name'],
                'qty' => $line['qty'],
                'priceFormatted' => $this->formatPrice((float) $line['price'], $currency, (int) $outcome->requestId),
            ];
        }
        $this->responseTimer->pad(200);
        return $result->setData([
            'ok' => true,
            'requestId' => $outcome->requestId,
            'incrementId' => $outcome->incrementId,
            'customerEmail' => $outcome->customerEmail,
            'totalRefundFormatted' => $this->formatPrice((float) $outcome->totalRefund, $currency, (int) $outcome->requestId),
            'currency' => $currency,
            'items' => $items,
            'viewReturnUrl' => $this->viewReturnUrl($outcome),
        ]);
    }

    /**
     * Fail.
     *
     * @param JsonResult $result
     * @param string $message
     * @return JsonResult
     */
    private function fail(JsonResult $result, string $message): JsonResult
    {
        $this->responseTimer->pad(200);
        return $result->setData(['ok' => false, 'error' => $message]);
    }

    /**
     * Uniform fail.
     *
     * @param JsonResult $result
     * @return JsonResult
     */
    private function uniformFail(JsonResult $result): JsonResult
    {
        $this->responseTimer->pad(200);
        return $result->setData([
            'ok' => false,
            'error' => (string) __('We could not find a matching order for that email.'),
        ]);
    }

    /**
     * The per-item seal declaration: the SPA sends `itemSeal`, the form-parity field is
     * `item_seal_opened`; an answer in the latter wins.
     *
     * @param array<string, mixed> $payload
     * @return array<int, bool>
     */
    private function parseSealAnswers(array $payload): array
    {
        $out = [];
        foreach (['itemSeal', 'item_seal_opened'] as $key) {
            $raw = $payload[$key] ?? null;
            if (is_array($raw)) {
                $out = array_replace($out, $this->normalizer->sealAnswers($raw));
            }
        }
        return $out;
    }

    /**
     * The request body, read once; null when it is over the size limit or its lists are over their limits.
     *
     * @return array<string, mixed>|null
     */
    private function readPayload(): ?array
    {
        if (!$this->payloadRead) {
            $this->payloadRead = true;
            $payload = $this->decodePayload();
            $this->payload = $payload !== null && $this->listsWithinLimits($payload) ? $payload : null;
        }
        return $this->payload;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodePayload(): ?array
    {
        $contentType = (string) $this->request->getHeader('Content-Type');
        if (!$this->declaredLengthWithinLimit($contentType)) {
            return null;
        }
        if (stripos($contentType, 'application/json') !== false) {
            $raw = (string) $this->request->getContent();
            if (strlen($raw) > self::MAX_BODY_BYTES) {
                return null;
            }
            if ($raw === '') {
                return [];
            }
            try {
                $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                return is_array($decoded) ? $decoded : [];
            } catch (\JsonException) {
                return [];
            }
        }
        if (strlen((string) $this->request->getContent()) > self::MAX_BODY_BYTES) {
            return null;
        }
        $post = $this->request->getPost();
        return $post !== null ? (array) $post->toArray() : [];
    }

    /**
     * Whether the body is within MAX_BODY_BYTES by its declared length, for every content type, before the body is
     * read or the parsed POST data is used. A multipart body is never in the raw input, so its declared length is the
     * only size there is to check: one without a length is refused.
     *
     * @param string $contentType
     * @return bool
     */
    private function declaredLengthWithinLimit(string $contentType): bool
    {
        $declared = max(
            (int) $this->request->getHeader('Content-Length'),
            (int) $this->request->getServer('CONTENT_LENGTH', ''),
        );
        if ($declared > self::MAX_BODY_BYTES) {
            return false;
        }
        return $declared > 0 || stripos($contentType, 'multipart/') === false;
    }

    /**
     * Whether each list has at most MAX_LIST_ENTRIES entries and all lists together at most MAX_LIST_VALUES values.
     *
     * @param array<string, mixed> $payload
     * @return bool
     */
    private function listsWithinLimits(array $payload): bool
    {
        $values = 0;
        foreach (self::LISTS as $key) {
            if (!isset($payload[$key]) || !is_array($payload[$key])) {
                continue;
            }
            if (count($payload[$key]) > self::MAX_LIST_ENTRIES) {
                return false;
            }
            $values += count($payload[$key], COUNT_RECURSIVE);
        }
        return $values <= self::MAX_LIST_VALUES;
    }

    /**
     * Format price; the plain amount when formatting fails, since the request is already stored.
     *
     * @param float $amount
     * @param string $currency
     * @param int $requestId
     * @return string
     */
    private function formatPrice(float $amount, string $currency, int $requestId): string
    {
        try {
            return (string) $this->priceCurrency->format(
                $amount,
                false,
                PriceCurrencyInterface::DEFAULT_PRECISION,
                null,
                $currency,
            );
        } catch (\Throwable $e) {
            $this->logger->warning(
                'EUWithdrawal Finalize: price format for request ' . $requestId . ' failed: ' . $e->getMessage(),
            );
            return sprintf('%.2f %s', $amount, $currency);
        }
    }

    /**
     * Remember the request for the success page; the request is already stored, so a failing session only costs
     * the page its own reference.
     *
     * @param int $requestId
     * @return void
     */
    private function rememberRequest(int $requestId): void
    {
        try {
            $this->withdrawalSession->setLastWithdrawalRequestId($requestId);
        } catch (\Throwable $e) {
            $this->logger->warning(
                'EUWithdrawal Finalize: session write for request ' . $requestId . ' failed: ' . $e->getMessage(),
            );
        }
    }

    /**
     * Link to the order the request was filed against; '' when it cannot be built, since the
     * request is already stored.
     *
     * @param SubmitOutcome $outcome
     * @return string
     */
    private function viewReturnUrl(SubmitOutcome $outcome): string
    {
        if ($outcome->orderEntityId === null) {
            return '';
        }
        try {
            return $this->urlBuilder->getUrl('sales/order/view', ['order_id' => $outcome->orderEntityId]);
        } catch (\Throwable $e) {
            $this->logger->warning(
                'EUWithdrawal Finalize: order link for request ' . $outcome->requestId . ' failed: ' . $e->getMessage(),
            );
            return '';
        }
    }

    /**
     * Create csrf validation exception.
     *
     * @param \Magento\Framework\App\RequestInterface $request
     * @return ?InvalidRequestException
     */
    public function createCsrfValidationException(\Magento\Framework\App\RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Validate for csrf. A refused body passes: execute() answers it with the uniform failure and does nothing else.
     *
     * @param \Magento\Framework\App\RequestInterface $request
     * @return ?bool
     */
    public function validateForCsrf(\Magento\Framework\App\RequestInterface $request): ?bool
    {
        $payload = $this->readPayload();
        if ($payload === null) {
            return true;
        }
        $headerKey = (string) $this->request->getHeader('X-Magento-Form-Key');
        $bodyKey = (string) ($payload['formKey'] ?? $payload['form_key'] ?? '');
        $presented = $headerKey !== '' ? $headerKey : $bodyKey;
        if ($presented === '') {
            return false;
        }
        $request->setParam('form_key', $presented);
        return $this->formKeyValidator->validate($request);
    }
}
