<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Waiver;

use MageMe\EUWithdrawal\Model\ResourceModel\WaiverEvent as WaiverEventResource;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;

class WaiverEventWriter
{
    public const TABLE = 'mm_eu_withdrawal_waiver_event';

    /**
     * Constructor.
     *
     * @param ResourceConnection $resource
     * @param WaiverEventReader $reader
     * @param WaiverEventResource $eventResource
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly WaiverEventReader $reader,
        private readonly WaiverEventResource $eventResource,
    ) {
    }

    /**
     * Run the work in one transaction that holds the cart line's lock.
     *
     * Every waiver record of a cart line is written under this lock, so records written together in the work and a
     * revoke of the line never interleave: the revoke comes wholly before or wholly after them.
     *
     * @param int $quoteItemId
     * @param callable $work
     * @return mixed what the work returns
     */
    public function withCartLineLock(int $quoteItemId, callable $work): mixed
    {
        return $this->withCartLinesLock([$quoteItemId], $work);
    }

    /**
     * Run the work in one transaction that holds the locks of all the cart lines, taken in ascending order.
     *
     * Work that writes or revokes the waiver of several lines of a cart runs under the locks of all of them, so a
     * revoke of the cart never lands between two of its lines. Inside a transaction the caller opened, the locks are
     * taken in it and held until the caller ends it.
     *
     * @param int[] $quoteItemIds
     * @param callable $work
     * @return mixed what the work returns
     */
    public function withCartLinesLock(array $quoteItemIds, callable $work): mixed
    {
        $quoteItemIds = array_values(array_unique(array_map('intval', $quoteItemIds)));
        sort($quoteItemIds);
        return $this->inTransaction(function () use ($quoteItemIds, $work): mixed {
            foreach ($quoteItemIds as $quoteItemId) {
                $this->eventResource->lockCartLine($quoteItemId);
            }
            return $work();
        });
    }

    /**
     * Insert the event unless a matching one already exists.
     *
     * A cart line event recorded for waiver texts that have changed since, for example after a new billing
     * country, is replaced: the customer has just accepted the current texts.
     *
     * @param array<string,mixed> $event
     * @return bool true if inserted or replaced, false if the existing event was kept
     */
    public function write(array $event): bool
    {
        $conn = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        return $this->inTransaction(function () use ($conn, $table, $event): bool {
            $this->lockIfCartLine($event);
            $select = $conn->select()->from($table, ['event_id', 'waiver_text_hash']);
            $this->applyIdentityKey($select, $event);
            $select->forUpdate(true)->limit(1);
            $existing = $conn->fetchRow($select);
            if ($existing) {
                if (!$this->isCartLineEventForOtherTexts($existing, $event)) {
                    return false;
                }
                $conn->update($table, $this->buildRow($event), ['event_id = ?' => (int) $existing['event_id']]);
                return true;
            }
            $conn->insert($table, $this->buildRow($event));
            return true;
        });
    }

    /**
     * Insert the event, or update the existing matching row in place.
     *
     * @param array<string,mixed> $event
     * @return bool true if inserted, false if an existing row was updated
     */
    public function upsert(array $event): bool
    {
        $conn = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        return $this->inTransaction(function () use ($conn, $table, $event): bool {
            $this->lockIfCartLine($event);
            $select = $conn->select()->from($table, ['event_id']);
            $this->applyIdentityKey($select, $event);
            $select->forUpdate(true)->limit(1);
            $existing = $conn->fetchOne($select);
            if ($existing !== false) {
                $conn->update($table, $this->buildRow($event), ['event_id = ?' => (int) $existing]);
                return false;
            }
            $conn->insert($table, $this->buildRow($event));
            return true;
        });
    }

    /**
     * Record that the customer withdrew the waiver on a cart line by unticking a waiver checkbox.
     *
     * Appends an affirmation with consent 0 when the line holds a consent recorded since its last revoke. The
     * earlier events are kept as they are and no longer count; a consent given afterwards is recorded anew.
     *
     * @param array<string,mixed> $event the cart line event: quote_item_id, texts, locale, jurisdiction, ip, ...
     * @return bool true if the revoke was recorded, false when the line held no consent
     */
    public function revoke(array $event): bool
    {
        $quoteItemId = (int) ($event['quote_item_id'] ?? 0);
        if ($quoteItemId <= 0) {
            throw new \InvalidArgumentException('quote_item_id required');
        }
        return $this->withCartLineLock($quoteItemId, function () use ($event, $quoteItemId): bool {
            $hasConsent = false;
            foreach ($this->reader->findQuoteEvents($quoteItemId) as $existing) {
                if ((int) ($existing['consent_value'] ?? 0) === 1) {
                    $hasConsent = true;
                    break;
                }
            }
            if (!$hasConsent) {
                return false;
            }
            $this->resource->getConnection()->insert(
                $this->resource->getTableName(self::TABLE),
                $this->buildRow(array_merge($event, [
                    'order_id' => 0,
                    'quote_item_id' => $quoteItemId,
                    'order_item_id' => null,
                    'event_type' => WaiverEventReader::EVT_AFFIRM,
                    'consent_value' => 0,
                ]))
            );
            return true;
        });
    }

    /**
     * Withdraw the waiver a cart line holds for other words than the event's, before the event is recorded.
     *
     * Appends an affirmation with consent 0, stamped with the words withdrawn, when the line holds a record given
     * since its last revoke whose fingerprint differs from the event's. The earlier records are kept as they are, and
     * the event written next is a new record of its own time instead of replacing them.
     *
     * @param array<string,mixed> $event the cart line event about to be written: quote_item_id, waiver_text_hash, ip, ...
     * @return bool true if a revoke was recorded
     */
    public function revokeOtherWording(array $event): bool
    {
        $quoteItemId = (int) ($event['quote_item_id'] ?? 0);
        if ($quoteItemId <= 0) {
            throw new \InvalidArgumentException('quote_item_id required');
        }
        $hash = (string) ($event['waiver_text_hash'] ?? '');
        if ($hash === '') {
            return false;
        }
        return $this->withCartLineLock($quoteItemId, function () use ($event, $quoteItemId, $hash): bool {
            foreach ($this->reader->findQuoteEvents($quoteItemId) as $existing) {
                if ((int) ($existing['consent_value'] ?? 0) !== 1
                    || hash_equals($hash, (string) ($existing['waiver_text_hash'] ?? ''))
                ) {
                    continue;
                }
                $this->resource->getConnection()->insert(
                    $this->resource->getTableName(self::TABLE),
                    $this->buildRow([
                        'order_id' => 0,
                        'quote_item_id' => $quoteItemId,
                        'event_type' => WaiverEventReader::EVT_AFFIRM,
                        'consent_value' => 0,
                        'waiver_text_snapshot' => $existing['waiver_text_snapshot'] ?? null,
                        'waiver_text_hash' => $existing['waiver_text_hash'] ?? null,
                        'locale' => $existing['locale'] ?? null,
                        'jurisdiction' => $existing['jurisdiction'] ?? null,
                        'product_sku' => $event['product_sku'] ?? null,
                        'ip' => $event['ip'] ?? null,
                        'user_agent' => $event['user_agent'] ?? null,
                    ])
                );
                return true;
            }
            return false;
        });
    }

    /**
     * Run the work in a transaction of its own, or in the caller's when one is open.
     *
     * A transaction the caller opened is left to the caller: a failure reaches it as the exception alone, without a
     * nested rollback that would make its commit fail.
     *
     * @param callable $work
     * @return mixed what the work returns
     */
    private function inTransaction(callable $work): mixed
    {
        $conn = $this->resource->getConnection();
        if ((int) $conn->getTransactionLevel() > 0) {
            return $work();
        }
        $conn->beginTransaction();
        try {
            $result = $work();
            $conn->commit();
            return $result;
        } catch (\Throwable $t) {
            $conn->rollBack();
            throw $t;
        }
    }

    /**
     * Take the cart line's lock when the event belongs to a cart line.
     *
     * @param array<string,mixed> $event
     * @return void
     */
    private function lockIfCartLine(array $event): void
    {
        if ($this->isCartLineEvent($event)) {
            $this->eventResource->lockCartLine((int) $event['quote_item_id']);
        }
    }

    /**
     * Whether the event is recorded on a cart line, before the order exists.
     *
     * @param array<string,mixed> $event
     * @return bool
     */
    private function isCartLineEvent(array $event): bool
    {
        return (int) ($event['order_id'] ?? 0) === 0 && !empty($event['quote_item_id']);
    }

    /**
     * Whether the existing event is on a cart line and was recorded for other waiver texts than the new one.
     *
     * @param array<string,mixed> $existing
     * @param array<string,mixed> $event
     * @return bool
     */
    private function isCartLineEventForOtherTexts(array $existing, array $event): bool
    {
        $hash = (string) ($event['waiver_text_hash'] ?? '');
        return (int) ($event['order_id'] ?? 0) === 0
            && !empty($event['quote_item_id'])
            && $hash !== ''
            && !hash_equals($hash, (string) ($existing['waiver_text_hash'] ?? ''));
    }

    /**
     * @param Select $select
     * @param array<string,mixed> $event
     * @return void
     */
    private function applyIdentityKey(Select $select, array $event): void
    {
        $select->where('event_type = ?', (string) $event['event_type']);
        if ($this->isCartLineEvent($event)) {
            $select->where('quote_item_id = ?', (int) $event['quote_item_id'])
                   ->where('order_id = ?', 0)
                   ->where('consent_value = ?', 1);
            $lastRevokeId = $this->reader->lastRevokeId((int) $event['quote_item_id']);
            if ($lastRevokeId > 0) {
                $select->where('event_id > ?', $lastRevokeId);
            }
        } elseif (!empty($event['order_item_id'])) {
            $select->where('order_item_id = ?', (int) $event['order_item_id']);
        } else {
            throw new \InvalidArgumentException('Either quote_item_id or order_item_id required');
        }
    }

    /**
     * @param array<string,mixed> $event
     * @return array<string,mixed>
     */
    private function buildRow(array $event): array
    {
        return [
            'order_id' => (int) ($event['order_id'] ?? 0),
            'quote_item_id' => $event['quote_item_id'] ?? null,
            'order_item_id' => $event['order_item_id'] ?? null,
            'event_type' => (string) $event['event_type'],
            'consent_value' => (int) ($event['consent_value'] ?? 0),
            'waiver_text_snapshot' => $event['waiver_text_snapshot'] ?? null,
            'waiver_text_hash' => $event['waiver_text_hash'] ?? null,
            'locale' => $event['locale'] ?? null,
            'jurisdiction' => $event['jurisdiction'] ?? null,
            'product_sku' => $event['product_sku'] ?? null,
            'customer_email' => $event['customer_email'] ?? null,
            'performance_trigger' => $event['performance_trigger'] ?? null,
            'confirmation_sent_at' => $event['confirmation_sent_at'] ?? null,
            'ip' => $this->packIp((string) ($event['ip'] ?? '')),
            'user_agent' => isset($event['user_agent'])
                ? mb_substr((string) $event['user_agent'], 0, 512)
                : null,
        ];
    }

    /**
     * The address in its packed binary form; null when it is not an IP address.
     *
     * @param string $ip
     * @return string|null
     */
    private function packIp(string $ip): ?string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        return $packed === false ? null : $packed;
    }
}
