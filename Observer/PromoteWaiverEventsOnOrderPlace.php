<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Observer;

use MageMe\EUWithdrawal\Model\ModuleConfig;
use MageMe\EUWithdrawal\Model\Waiver\WaiverConsentCheck;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventReader;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventWriter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Psr\Log\LoggerInterface;

class PromoteWaiverEventsOnOrderPlace implements ObserverInterface
{
    public const TABLE = 'mm_eu_withdrawal_waiver_event';

    /**
     * Constructor.
     *
     * @param ResourceConnection $resource
     * @param ManagerInterface $eventManager
     * @param WaiverEventReader $reader
     * @param ModuleConfig $moduleConfig
     * @param LoggerInterface $logger
     * @param WaiverEventWriter $writer
     * @param WaiverConsentCheck $consentCheck
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ManagerInterface $eventManager,
        private readonly WaiverEventReader $reader,
        private readonly ModuleConfig $moduleConfig,
        private readonly LoggerInterface $logger,
        private readonly WaiverEventWriter $writer,
        private readonly WaiverConsentCheck $consentCheck,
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
        /** @var OrderInterface $order */
        $order = $observer->getEvent()->getOrder();
        if (!$order || !$order->getEntityId()) {
            return;
        }
        if (!$this->moduleConfig->isEnabled((int) $order->getStoreId())) {
            return;
        }

        try {
            $conn = $this->resource->getConnection();
            $table = $this->resource->getTableName(self::TABLE);

            $lines = [];
            foreach ($order->getAllVisibleItems() as $item) {
                $quoteItemId = (int) $item->getQuoteItemId();
                if ($quoteItemId > 0) {
                    $lines[$quoteItemId] = $item;
                }
            }
            if ($lines !== []) {
                $this->writer->withCartLinesLock(
                    array_keys($lines),
                    function () use ($conn, $table, $order, $lines) {
                        foreach ($lines as $quoteItemId => $item) {
                            $this->bindWaiver($conn, $table, $order, $item, $quoteItemId);
                        }
                    }
                );
            }

            $orderId = (int) $order->getEntityId();
            $grouped = $this->reader->findEventsForOrder($orderId);
            $itemsForAudit = [];
            foreach ($grouped as $itemId => $eventRows) {
                if ($itemId <= 0) {
                    continue;
                }
                $first = $eventRows[0] ?? null;
                if ($first === null) {
                    continue;
                }
                $hash = $first['waiver_text_hash'] ?? null;
                if ($hash === null || $hash === '') {
                    continue;
                }
                $itemsForAudit[] = [
                    'sku'               => (string) ($first['product_sku'] ?? ''),
                    'waiver_text_hash'  => (string) $hash,
                    'locale'            => (string) ($first['locale'] ?? ''),
                    'jurisdiction'      => (string) ($first['jurisdiction'] ?? ''),
                ];
            }
            if (count($itemsForAudit) > 0) {
                $this->eventManager->dispatch('mageme_eu_withdrawal_audit_waiver_collected', [
                    'order_id' => $orderId,
                    'items'    => $itemsForAudit,
                    'count'    => count($itemsForAudit),
                ]);
            }
        } catch (\Throwable $t) {
            $this->logger->error(
                'MageMe_EUWithdrawal: waiver-event promotion failed at order place for order '
                . (int) $order->getEntityId() . '; order placement is unaffected.',
                ['exception' => $t],
            );
        }
    }

    /**
     * Bind the cart line's waiver to the order line: the affirmation, the express consent and the acknowledgment
     * recorded since the line's last revoke, whatever wording they were given to. A line that lacks one of them keeps
     * its records unbound, so the order is placed without the waiver.
     * The binding runs after the order is saved, so a revoke that commits while the order is being placed (during the
     * payment call, for example) leaves the order without its waiver, and the consumer keeps the right of withdrawal.
     *
     * @param AdapterInterface $conn
     * @param string $table
     * @param OrderInterface $order
     * @param OrderItemInterface $item
     * @param int $quoteItemId
     * @return void
     */
    private function bindWaiver(
        AdapterInterface $conn,
        string $table,
        OrderInterface $order,
        OrderItemInterface $item,
        int $quoteItemId,
    ): void {
        $eventIds = $this->consentCheck->countingSet($this->reader->findQuoteEvents($quoteItemId));
        if ($eventIds === []) {
            return;
        }
        $conn->update(
            $table,
            [
                'order_id' => (int) $order->getEntityId(),
                'order_item_id' => (int) $item->getItemId(),
                'customer_email' => (string) $order->getCustomerEmail(),
                'product_sku' => (string) $item->getSku(),
            ],
            [
                'order_id = ?' => 0,
                'quote_item_id = ?' => $quoteItemId,
                'event_id IN (?)' => $eventIds,
            ],
        );
    }
}
