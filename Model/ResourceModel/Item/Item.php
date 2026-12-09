<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\ResourceModel\Item;

use MageMe\EUWithdrawal\Api\Data\RequestInterface;
use MageMe\EUWithdrawal\Model\ResourceModel\Request;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

class Item extends AbstractDb
{
    public const DB_TABLE = 'mm_eu_withdrawal_item';

    private const TABLE_ORDER_ITEM = 'sales_order_item';

    /**
     * Construct.
     *
     * @return void
     */
    protected function _construct(): void
    {
        $this->_init(self::DB_TABLE, 'item_id');
    }

    /**
     * The request's item lines for the receipt, with the ordered product's name, in order item order.
     *
     * @param int $requestId
     * @return array<int, array<string, string|null>> order_item_id, sku, qty_withdraw, refund_amount, name
     */
    public function fetchReceiptLines(int $requestId): array
    {
        $conn = $this->getConnection();

        return $conn->fetchAll(
            $conn->select()
                ->from(
                    ['i' => $this->getMainTable()],
                    ['order_item_id', 'sku', 'qty_withdraw', 'refund_amount'],
                )
                ->joinLeft(
                    ['soi' => $this->getTable(self::TABLE_ORDER_ITEM)],
                    'soi.item_id = i.order_item_id',
                    ['name'],
                )
                ->where('i.request_id = ?', $requestId)
                ->order('i.order_item_id ASC'),
        );
    }

    /**
     * Whether a pending or approved withdrawal request covers any of the order lines.
     *
     * @param int[] $orderItemIds
     * @return bool
     */
    public function hasOpenRequestForOrderItems(array $orderItemIds): bool
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from(['i' => $this->getMainTable()], ['item_id'])
            ->join(
                ['r' => $this->getTable(Request::DB_TABLE)],
                'r.request_id = i.request_id',
                []
            )
            ->where('i.order_item_id IN (?)', array_map('intval', $orderItemIds))
            ->where('r.status IN (?)', [RequestInterface::STATUS_PENDING, RequestInterface::STATUS_APPROVED])
            ->limit(1);
        return $connection->fetchOne($select) !== false;
    }

    /**
     * Run $work in a transaction holding the order row lock that request creation takes.
     *
     * @param int $orderId
     * @param callable(): mixed $work
     * @return mixed what $work returns
     */
    public function withOrderLock(int $orderId, callable $work): mixed
    {
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            $connection->fetchOne(
                $connection->select()
                    ->from($this->getTable('sales_order'), ['entity_id'])
                    ->where('entity_id = ?', $orderId)
                    ->forUpdate(true)
            );
            $result = $work();
            $connection->commit();
            return $result;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }
}
