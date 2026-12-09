<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Security;

use MageMe\EUWithdrawal\Exception\ItemCapacityExceededException;
use MageMe\EUWithdrawal\Exception\NoEligibleItemsException;
use MageMe\EUWithdrawal\Exception\TooManyAttemptsException;
use MageMe\EUWithdrawal\Model\Config;
use MageMe\EUWithdrawal\Model\Mail\WithdrawalNotificationSender;
use MageMe\EUWithdrawal\Model\Request\CreateRequestInput;
use MageMe\EUWithdrawal\Model\Request\CreateRequestResult;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Psr\Log\LoggerInterface;

class AntiEnumeration
{
    /**
     * Constructor.
     *
     * @param RateLimiter $rateLimiter
     * @param LoggerInterface $logger
     * @param EventManager $eventManager
     * @param Config $config
     * @param WithdrawalNotificationSender $notificationSender
     */
    public function __construct(
        private readonly RateLimiter $rateLimiter,
        private readonly LoggerInterface $logger,
        private readonly EventManager $eventManager,
        private readonly Config $config,
        private readonly WithdrawalNotificationSender $notificationSender,
    ) {
    }

    /**
     * Shared enumeration-safe create pipeline for every submission channel.
     * Enforces the rate-limit gate, audits the outcome, and on success sends
     * the submission notification. It keeps no session state: the storefront
     * controllers record the success-page marker themselves. Returns the
     * create result; a throttled request throws
     * TooManyAttemptsException before the action runs, and domain exceptions
     * from $action propagate so the caller can map them to its own response.
     * Any other failure is logged and audited as `error` before it propagates.
     *
     * @param CreateRequestInput $input
     * @param callable(CreateRequestInput): CreateRequestResult $action
     * @return CreateRequestResult
     * @throws TooManyAttemptsException
     * @throws \Throwable
     */
    public function process(CreateRequestInput $input, callable $action): CreateRequestResult
    {
        $ipHash = $this->hashIp($input->ip ?? '');
        try {
            return $this->run($input, $action, $ipHash);
        } catch (ItemCapacityExceededException | NoEligibleItemsException | TooManyAttemptsException $e) {
            // User-actionable refusals the caller maps to its own message. The domain
            // failures fire only after the order and identity are verified, and the limit
            // refusal does not depend on any order, so neither tells a non-owner anything.
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->warning('EUWithdrawal submit threw: ' . $e->getMessage(), ['ip_hash' => $ipHash]);
            $this->audit($ipHash, 'error');
            throw $e;
        }
    }

    /**
     * @param callable(CreateRequestInput): CreateRequestResult $action
     * @throws TooManyAttemptsException
     */
    private function run(CreateRequestInput $input, callable $action, string $ipHash): CreateRequestResult
    {
        if (!$this->rateLimiter->allow($ipHash)) {
            $this->audit($ipHash, 'rate_limited');
            $this->eventManager->dispatch(
                'mageme_eu_withdrawal_anti_enumeration_throttled',
                [
                    'endpoint'       => 'withdrawal_submit',
                    'ip'             => $ipHash,
                    'attempts'       => $this->rateLimiter->getBudget(),
                    'window_seconds' => $this->rateLimiter->getWindowSeconds(),
                ],
            );
            throw new TooManyAttemptsException();
        }

        $result = $action($input);

        if ($result->isSuccess()) {
            $this->auditFiled($ipHash, (int) $result->getRequestId());
            $this->notify($input, $result);
        } else {
            $this->audit($ipHash, 'silent_failure');
        }

        return $result;
    }

    /**
     * Send the submission-confirmation notification (and its merchant BCC) for
     * a successfully created request, in the request's locale (the one of the
     * order's store view, as on the receipt), not the storefront's. The request is
     * already stored, so a failure is logged with its id and never reaches the caller.
     *
     * @param CreateRequestInput $input
     * @param CreateRequestResult $result
     * @return void
     */
    private function notify(CreateRequestInput $input, CreateRequestResult $result): void
    {
        try {
            $this->notificationSender->send(
                toEmail: $input->customerEmail,
                consumerName: $input->customerName,
                orderIncrementId: $input->orderIncrementId,
                withdrawalIncrementId: sprintf('%09d', (int) $result->getRequestId()),
                locale: $this->normaliseLocale((string) $result->getLocale()),
                storeId: (int) $result->getStoreId(),
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf(
                    'EUWithdrawal: the submission notification failed after request %d was filed: %s',
                    (int) $result->getRequestId(),
                    $e->getMessage(),
                ),
                ['exception' => $e],
            );
        }
    }

    /**
     * Accept any well-formed `xx_XX` locale tag so multi-language stores get a
     * localised email; fall back to en_US for anything else (e.g. a store code
     * passed in by mistake).
     *
     * @param string $input
     * @return string
     */
    private function normaliseLocale(string $input): string
    {
        return preg_match('/^[a-z]{2}_[A-Z]{2}$/', $input) === 1 ? $input : 'en_US';
    }

    /**
     * Hash ip.
     *
     * @param string $ip
     * @return string
     */
    private function hashIp(string $ip): string
    {
        return hash('sha256', $ip . '|' . $this->config->getIpHashSalt());
    }

    /**
     * The request is already committed: a failing listener is logged with the request ID and the request stays filed.
     *
     * @param string $ipHash
     * @param int $requestId
     * @return void
     */
    private function auditFiled(string $ipHash, int $requestId): void
    {
        try {
            $this->audit($ipHash, 'accepted');
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf(
                    'EUWithdrawal: mageme_eu_withdrawal_submit_attempt failed after request %d was filed: %s',
                    $requestId,
                    $e->getMessage(),
                ),
                ['exception' => $e],
            );
        }
    }

    /**
     * Audit.
     *
     * @param string $ipHash
     * @param string $outcome
     * @return void
     */
    private function audit(string $ipHash, string $outcome): void
    {
        $this->eventManager->dispatch(
            'mageme_eu_withdrawal_submit_attempt',
            ['ip_hash' => $ipHash, 'outcome' => $outcome],
        );
    }
}
