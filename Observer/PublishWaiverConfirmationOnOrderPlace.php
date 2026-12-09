<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Observer;

use MageMe\EUWithdrawal\Model\ModuleConfig;
use MageMe\EUWithdrawal\Model\Queue\WaiverConfirmationConsumer;
use MageMe\EUWithdrawal\Model\Queue\WaiverConfirmationStateRepository;
use MageMe\EUWithdrawal\Model\Scope\WithdrawalScope;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventReader;
use MageMe\EUWithdrawal\Plugin\Sales\OrderPlacementGuard;
use MageMe\EUWithdrawal\Service\DigitalContentDetector;
use Magento\Framework\Event\Observer;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

class PublishWaiverConfirmationOnOrderPlace implements ObserverInterface
{
    /**
     * Constructor.
     *
     * @param DigitalContentDetector $detector
     * @param WaiverConfirmationConsumer $consumer
     * @param WaiverConfirmationStateRepository $stateRepo
     * @param LoggerInterface $logger
     * @param ModuleConfig $moduleConfig
     * @param ScopeConfigInterface $scopeConfig
     * @param WithdrawalScope $withdrawalScope
     * @param WaiverEventReader $waiverEvents
     */
    public function __construct(
        private readonly DigitalContentDetector $detector,
        private readonly WaiverConfirmationConsumer $consumer,
        private readonly WaiverConfirmationStateRepository $stateRepo,
        private readonly LoggerInterface $logger,
        private readonly ModuleConfig $moduleConfig,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly WithdrawalScope $withdrawalScope,
        private readonly WaiverEventReader $waiverEvents,
    ) {
    }

    /**
     * Execute.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getOrder();
        if (!$order || !$order->getEntityId()) {
            return;
        }
        // The order is already placed: nothing here may fail the checkout.
        try {
            $this->confirm($order);
        } catch (\Throwable $t) {
            $this->logger->error(
                'MageMe_EUWithdrawal: waiver confirmation failed at order place for order '
                . $order->getEntityId() . '; order placement is unaffected.',
                ['exception' => $t],
            );
        }
    }

    /**
     * Send the waiver confirmation of a just-placed order that needs one.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return void
     */
    private function confirm($order): void
    {
        $storeId = (int) $order->getStoreId();
        $scopeId = $storeId > 0 ? $storeId : null;
        if (!$this->moduleConfig->isEnabled($scopeId)
            || !$this->scopeConfig->isSetFlag(OrderPlacementGuard::XML_DIGITAL_ENABLED, ScopeInterface::SCOPE_STORE, $scopeId)
            || !$this->withdrawalScope->orderInScope($order)
        ) {
            return;
        }
        $orderId = (int) $order->getEntityId();
        $waived = array_filter(
            $this->detector->filterDigitalItems($order->getAllVisibleItems()),
            fn ($item): bool => $this->waiverEvents->hasBothConsents($orderId, (int) $item->getItemId()),
        );
        // No waiver was given, for example on an order created in the admin: nothing to confirm.
        if ($waived === []) {
            return;
        }
        if ($this->stateRepo->getByOrderId($orderId) !== null) {
            return; // idempotent — already handled.
        }
        $this->stateRepo->markPending($orderId);
        // Sent right away, not through the queue: Art. 16(m) needs the
        // confirmation before performance starts, and a download can follow
        // the order within seconds. A failed send is not lost: the consumer
        // records it and the retry cron sends it again.
        $this->consumer->process($orderId);
    }
}
