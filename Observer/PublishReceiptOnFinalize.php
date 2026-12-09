<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Observer;

use MageMe\EUWithdrawal\Model\ModuleConfig;
use MageMe\EUWithdrawal\Model\Queue\ReceiptSendPublisher;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

class PublishReceiptOnFinalize implements ObserverInterface
{
    /**
     * Constructor.
     *
     * @param ReceiptSendPublisher $publisher
     * @param ManagerInterface $eventManager
     * @param ModuleConfig $moduleConfig
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ReceiptSendPublisher $publisher,
        private readonly ManagerInterface $eventManager,
        private readonly ModuleConfig $moduleConfig,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Queue the receipt of a filed request. The request is already committed, so a failure here is logged with the
     * request ID and leaves the other observers of the event to run; the receipt stays pending and the receipt retry
     * runner queues it later.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        if (!$this->moduleConfig->isEnabled()) {
            return;
        }
        $requestId = (int) $observer->getEvent()->getData('request_id');
        if ($requestId <= 0) {
            return;
        }
        try {
            $messageId = $this->publisher->publish($requestId);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('EUWithdrawal: the receipt of request %d could not be queued: %s', $requestId, $e->getMessage()),
                ['exception' => $e],
            );
            return;
        }
        $this->eventManager->dispatch('mageme_eu_withdrawal_audit_receipt_queued', [
            'request_id' => $requestId,
            'topic'      => ReceiptSendPublisher::TOPIC,
            'message_id' => $messageId,
        ]);
    }
}
