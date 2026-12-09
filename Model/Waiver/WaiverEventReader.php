<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Waiver;

use MageMe\EUWithdrawal\Model\ResourceModel\WaiverEvent\CollectionFactory as WaiverEventCollectionFactory;

class WaiverEventReader
{
    public const TABLE = 'mm_eu_withdrawal_waiver_event';

    public const EVT_CONSENT  = 'digital_consent_express';
    public const EVT_LOSS     = 'digital_loss_acknowledged';
    public const EVT_AFFIRM   = 'digital_consent_ui_affirmed';
    public const EVT_CONFIRM  = 'confirmation_sent';
    public const EVT_PERF     = 'performance_started';

    /**
     * Constructor.
     *
     * @param WaiverEventCollectionFactory $collectionFactory
     */
    public function __construct(private readonly WaiverEventCollectionFactory $collectionFactory)
    {
    }

    /**
     * Whether the order line holds the express consent and the acknowledgment, neither revoked since.
     *
     * @param int $orderId
     * @param int $orderItemId
     * @return bool
     */
    public function hasBothConsents(int $orderId, int $orderItemId): bool
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('order_id', $orderId)
            ->addFieldToFilter('order_item_id', $orderItemId)
            ->addFieldToFilter('event_type', ['in' => [self::EVT_AFFIRM, self::EVT_CONSENT, self::EVT_LOSS]]);
        $types = [];
        foreach ($this->sinceLastRevoke($this->rows($collection->getItems())) as $event) {
            if ((int) ($event['consent_value'] ?? 0) === 1) {
                $types[(string) $event['event_type']] = true;
            }
        }
        return isset($types[self::EVT_CONSENT], $types[self::EVT_LOSS]);
    }

    /**
     * Has confirmation sent.
     *
     * @param int $orderId
     * @param int $orderItemId
     * @return bool
     */
    public function hasConfirmationSent(int $orderId, int $orderItemId): bool
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('order_id', $orderId)
            ->addFieldToFilter('order_item_id', $orderItemId)
            ->addFieldToFilter('event_type', self::EVT_CONFIRM)
            ->setPageSize(1);
        return (bool) $collection->getFirstItem()->getData('confirmation_sent_at');
    }

    /**
     * Has performance started.
     *
     * @param int $orderId
     * @param int $orderItemId
     * @return bool
     */
    public function hasPerformanceStarted(int $orderId, int $orderItemId): bool
    {
        return $this->performanceStartedAt($orderId, $orderItemId) !== null;
    }

    /**
     * When the waiver confirmation email for the line was sent (UTC), or null.
     *
     * @param int $orderId
     * @param int $orderItemId
     * @return ?string
     */
    public function confirmationSentAt(int $orderId, int $orderItemId): ?string
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('order_id', $orderId)
            ->addFieldToFilter('order_item_id', $orderItemId)
            ->addFieldToFilter('event_type', self::EVT_CONFIRM)
            ->setOrder('confirmation_sent_at', 'ASC')
            ->setPageSize(1);
        $value = $collection->getFirstItem()->getData('confirmation_sent_at');
        return $value ? (string) $value : null;
    }

    /**
     * When performance of the line started (UTC), or null.
     *
     * A start recorded by the removed virtual timer (the confirmation email
     * counted as the start) is not a start of performance and is skipped.
     *
     * @param int $orderId
     * @param int $orderItemId
     * @return ?string
     */
    public function performanceStartedAt(int $orderId, int $orderItemId): ?string
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('order_id', $orderId)
            ->addFieldToFilter('order_item_id', $orderItemId)
            ->addFieldToFilter('event_type', self::EVT_PERF)
            ->addFieldToFilter(
                'performance_trigger',
                [['neq' => PerformanceDetector::TRIGGER_VIRTUAL_TIMER], ['null' => true]]
            )
            ->setOrder('created_at', 'ASC')
            ->setPageSize(1);
        $value = $collection->getFirstItem()->getData('created_at');
        return $value ? (string) $value : null;
    }

    /** @return array<int, list<array<string,mixed>>> keyed by order_item_id */
    public function findEventsForOrder(int $orderId): array
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('order_id', $orderId)->setOrder('created_at', 'ASC');
        $grouped = [];
        foreach ($collection->getItems() as $event) {
            $row = $event->getData();
            $itemId = (int) ($row['order_item_id'] ?? 0);
            $grouped[$itemId][] = $row;
        }
        return $grouped;
    }

    /**
     * Events of the cart line that still count: those recorded after the line's last revoke.
     *
     * @param int $quoteItemId
     * @return list<array<string,mixed>>
     */
    public function findQuoteEvents(int $quoteItemId): array
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('quote_item_id', $quoteItemId)
            ->addFieldToFilter('order_id', 0)
            ->setOrder('created_at', 'ASC');
        return $this->sinceLastRevoke($this->rows($collection->getItems()));
    }

    /**
     * Event id of the cart line's last revoke, 0 when the customer never revoked the waiver on it.
     *
     * A revoke is an affirmation recorded with consent 0: the customer unticked a waiver checkbox.
     *
     * @param int $quoteItemId
     * @return int
     */
    public function lastRevokeId(int $quoteItemId): int
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('quote_item_id', $quoteItemId)
            ->addFieldToFilter('order_id', 0)
            ->addFieldToFilter('event_type', self::EVT_AFFIRM)
            ->addFieldToFilter('consent_value', 0)
            ->setOrder('event_id', 'DESC')
            ->setPageSize(1);
        return (int) $collection->getFirstItem()->getData('event_id');
    }

    /**
     * The events recorded after the last revoke among them; a revoke voids every earlier event of its line.
     *
     * @param list<array<string,mixed>> $events events of one line
     * @return list<array<string,mixed>>
     */
    public static function sinceLastRevoke(array $events): array
    {
        $lastRevoke = 0;
        foreach ($events as $event) {
            if (($event['event_type'] ?? '') === self::EVT_AFFIRM && (int) ($event['consent_value'] ?? 1) === 0) {
                $lastRevoke = max($lastRevoke, (int) ($event['event_id'] ?? 0));
            }
        }
        if ($lastRevoke === 0) {
            return $events;
        }
        return array_values(array_filter(
            $events,
            static fn (array $event): bool => (int) ($event['event_id'] ?? 0) > $lastRevoke
        ));
    }

    /**
     * Row data of collection items as a 0-based list; getItems() is keyed by entity id.
     *
     * @param array<int|string, \Magento\Framework\DataObject> $items
     * @return list<array<string,mixed>>
     */
    private function rows(array $items): array
    {
        return array_values(array_map(static fn ($event): array => $event->getData(), $items));
    }
}
