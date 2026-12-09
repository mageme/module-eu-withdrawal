<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Queue;

use MageMe\EUWithdrawal\Model\Mail\MailScope;
use MageMe\EUWithdrawal\Model\Notification\DlqAlerter;
use MageMe\EUWithdrawal\Model\Waiver\WaiverConfirmationBuilder;
use MageMe\EUWithdrawal\Model\Waiver\WaiverConfirmationDto;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEmailRenderer;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventReader;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventWriter;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

class WaiverConfirmationConsumer
{
    public const XML_BCC = 'mageme_eu_withdrawal/digital_waiver/email/bcc_merchant';

    /**
     * Lease pushed onto the state row when a send is claimed, so a worker that
     * dies mid-send releases the row to the retry cron after this window.
     */
    private const CLAIM_LEASE_SECONDS = 300;

    /**
     * Constructor.
     *
     * @param OrderRepositoryInterface $orderRepo
     * @param WaiverConfirmationBuilder $builder
     * @param WaiverEmailRenderer $renderer
     * @param WaiverEventWriter $writer
     * @param WaiverConfirmationStateRepository $stateRepo
     * @param RetryScheduler $retryScheduler
     * @param DlqAlerter $dlqAlerter
     * @param ScopeConfigInterface $config
     * @param LoggerInterface $logger
     * @param EventManager $eventManager
     * @param MailScope $mailScope
     */
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepo,
        private readonly WaiverConfirmationBuilder $builder,
        private readonly WaiverEmailRenderer $renderer,
        private readonly WaiverEventWriter $writer,
        private readonly WaiverConfirmationStateRepository $stateRepo,
        private readonly RetryScheduler $retryScheduler,
        private readonly DlqAlerter $dlqAlerter,
        private readonly ScopeConfigInterface $config,
        private readonly LoggerInterface $logger,
        private readonly EventManager $eventManager,
        private readonly MailScope $mailScope,
    ) {
    }

    /**
     * Process.
     *
     * @param int $orderId
     * @return void
     */
    public function process(int $orderId): void
    {
        $state = $this->stateRepo->getByOrderId($orderId);
        if ($state !== null && $state->status === WaiverConfirmationState::STATUS_SENT) {
            return;
        }

        // Atomically claim the send before the email goes out. A concurrent
        // worker or a redelivered MQ message finds the row already claimed (or
        // terminal) and skips, so the Art. 11a(4) confirmation is not sent twice.
        $attempts = ($state?->attempts ?? 0) + 1;
        if (!$this->stateRepo->claimForSend($orderId, $attempts, self::CLAIM_LEASE_SECONDS)) {
            return;
        }

        $order = null;
        $customerSent = false;
        try {
            $order = $this->orderRepo->get($orderId);
            $dto = $this->builder->build($order);
            $storeId = (int) $order->getStoreId();

            $this->sendCustomerEmail($dto, $storeId);
            $customerSent = true;
            $this->writeConfirmationEvents($orderId, $dto);
            $this->stateRepo->markSent($orderId);
            $this->eventManager->dispatch('mageme_eu_withdrawal_audit_waiver_confirmation_sent', [
                'order_id' => $orderId,
                'email'    => $dto->customerEmail,
                'attempts' => ($state?->attempts ?? 0) + 1,
            ]);
            $this->sendMerchantCopy($orderId, $dto, $storeId);
        } catch (\Throwable $e) {
            // Never re-throw: re-throwing makes Magento's MQ consumer reject(false)
            // and drop the message, so the Art. 11a(4) confirmation is lost with no
            // record. Persist retry/permanent state instead (MQ acks); the retry
            // cron republishes due rows. Mirrors ReceiptSendConsumer.
            if ($customerSent) {
                // The customer has the email; a retry would send it twice. Without
                // the confirmation record the item is simply not excluded.
                $this->logger->error(
                    'WaiverConfirmationConsumer: confirmation sent but not recorded: ' . $e->getMessage(),
                    ['order_id' => $orderId],
                );
                try {
                    // Terminal, so the retry cron never picks the claimed row up again.
                    $this->stateRepo->markSent($orderId);
                } catch (\Throwable $stateError) {
                    $this->logger->critical(
                        'WaiverConfirmationConsumer: confirmation sent, state not closed; check before the retry runs: '
                        . $stateError->getMessage(),
                        ['order_id' => $orderId],
                    );
                }
                return;
            }
            $this->scheduleRetryOrDlq($orderId, $order, $state, $e);
        }
    }

    /**
     * Send the customer's confirmation.
     *
     * @param WaiverConfirmationDto $dto
     * @param int $storeId
     * @return void
     */
    private function sendCustomerEmail(WaiverConfirmationDto $dto, int $storeId): void
    {
        // The customer copy follows the locale the waiver was signed in.
        $this->mailScope->send(
            $storeId,
            $dto->locale,
            fn() => $this->renderer->renderConsumer($dto, $storeId),
        );
    }

    /**
     * Send the merchant copy once the customer's confirmation is recorded.
     *
     * A failure is logged and not retried, so it never sends the customer's
     * confirmation a second time.
     *
     * @param int $orderId
     * @param WaiverConfirmationDto $dto
     * @param int $storeId
     * @return void
     */
    private function sendMerchantCopy(int $orderId, WaiverConfirmationDto $dto, int $storeId): void
    {
        $bccTo = (string) $this->config->getValue(self::XML_BCC, ScopeInterface::SCOPE_STORE, $storeId);
        if ($bccTo === '') {
            return;
        }
        try {
            $this->mailScope->send(
                $storeId,
                '',
                fn() => $this->renderer->renderMerchantBcc($dto, $storeId),
            );
        } catch (\Throwable $e) {
            $this->logger->warning(
                'WaiverConfirmationConsumer: merchant copy not sent: ' . $e->getMessage(),
                ['order_id' => $orderId],
            );
        }
    }

    /**
     * Write confirmation events.
     *
     * @param int $orderId
     * @param WaiverConfirmationDto $dto
     * @return void
     */
    private function writeConfirmationEvents(int $orderId, WaiverConfirmationDto $dto): void
    {
        foreach ($dto->items as $item) {
            $this->writer->write([
                'order_id'             => $orderId,
                'order_item_id'        => $item->orderItemId,
                'event_type'           => WaiverEventReader::EVT_CONFIRM,
                'consent_value'        => 1,
                'product_sku'          => $item->sku,
                'confirmation_sent_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * Schedule retry or dlq.
     *
     * @param int $orderId
     * @param ?OrderInterface $order null when the order itself could not be loaded
     * @param ?WaiverConfirmationState $state
     * @param \Throwable $e
     * @return void
     */
    private function scheduleRetryOrDlq(
        int $orderId,
        ?OrderInterface $order,
        ?WaiverConfirmationState $state,
        \Throwable $e,
    ): void
    {
        $attempts = ($state?->attempts ?? 0) + 1;
        $nextAt = $this->retryScheduler->next(
            $attempts,
            new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
        );
        if ($nextAt === null) {
            $this->stateRepo->markPermanent($orderId, $e->getMessage());
            $this->dlqAlerter->alertWaiverConfirmation(
                (string) ($order?->getIncrementId() ?? $orderId),
                (int) ($order?->getStoreId() ?? 0),
            );
            return;
        }
        $this->logger->warning(
            'WaiverConfirmationConsumer: confirmation send failed, retry scheduled: ' . $e->getMessage(),
            ['order_id' => $orderId, 'attempt' => $attempts],
        );
        $this->stateRepo->markRetry(
            $orderId,
            $attempts,
            $nextAt->format('Y-m-d H:i:s'),
            $e->getMessage()
        );
    }
}
