<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Cron;

use MageMe\EUWithdrawal\Api\Data\RequestInterface;
use MageMe\EUWithdrawal\Model\Queue\ReceiptSendPublisher;
use MageMe\EUWithdrawal\Model\Receipt\ReceiptAutoSendWindow;
use MageMe\EUWithdrawal\Model\ResourceModel\Request as RequestResource;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

class ReceiptRetryRunner
{
    public const TABLE_REQUEST = 'mm_eu_withdrawal_request';
    private const LIMIT = 50;
    private const LEASE_SECONDS = 300;

    /**
     * Constructor.
     *
     * @param ResourceConnection $resource
     * @param ReceiptSendPublisher $publisher
     * @param RequestResource $requestResource
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ReceiptSendPublisher $publisher,
        private readonly RequestResource $requestResource,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Execute.
     *
     * @return void
     */
    public function execute(): void
    {
        $conn = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE_REQUEST);
        $now = gmdate('Y-m-d H:i:s');
        $leaseUntil = gmdate('Y-m-d H:i:s', time() + self::LEASE_SECONDS);

        $conn->beginTransaction();
        try {
            $ids = array_map('intval', (array) $conn->fetchCol(
                $conn->select()
                    ->from($table, ['request_id'])
                    // `sending` rows past their lease belong to a worker that died
                    // mid-send; reclaim them alongside due `failed_retry` rows.
                    ->where('receipt_status IN (?)', ['failed_retry', 'sending'])
                    ->where('receipt_next_send_at <= ?', $now)
                    // Past the window a receipt goes out only by staff's Resend Receipt, which keeps its retries.
                    ->where(
                        sprintf('(%s > ? OR %s = 1)', RequestInterface::SUBMITTED_AT, RequestInterface::RECEIPT_RESEND_REQUESTED),
                        ReceiptAutoSendWindow::oldestSubmittedAt(time()),
                    )
                    ->where(RequestInterface::STATUS . ' != ?', RequestInterface::STATUS_ANONYMISED)
                    ->limit(self::LIMIT)
                    ->forUpdate(true)
            ));
            if ($ids !== []) {
                // Reset any reclaimed `sending` row to `failed_retry` so the
                // consumer can claim it again, and push next_send_at forward
                // (lease) so the every-minute cron can't re-select and double-send
                // before the consumer processes it.
                $conn->update(
                    $table,
                    ['receipt_status' => 'failed_retry', 'receipt_next_send_at' => $leaseUntil],
                    ['request_id IN (?)' => $ids],
                );
            }
            $ids = array_merge($ids, $this->claimStalePendingReceipts());
            $conn->commit();
        } catch (\Throwable $t) {
            $conn->rollBack();
            throw $t;
        }
        foreach ($ids as $id) {
            $this->publisher->publish((int) $id);
        }
    }

    /**
     * Receipts left pending and never attempted, whose queue message may be lost, while their request is inside
     * the auto-send window (ReceiptAutoSendWindow). A failure here is logged and leaves
     * the due rows of this run to go out.
     *
     * @return list<int>
     */
    private function claimStalePendingReceipts(): array
    {
        $now = time();
        try {
            return $this->requestResource->claimStalePendingReceipts(
                gmdate('Y-m-d H:i:s', $now),
                gmdate('Y-m-d H:i:s', $now - RequestResource::PENDING_RECEIPT_REPUBLISH_SECONDS),
                ReceiptAutoSendWindow::oldestSubmittedAt($now),
                gmdate('Y-m-d H:i:s', $now + RequestResource::PENDING_RECEIPT_REPUBLISH_SECONDS),
                self::LIMIT,
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('EUWithdrawal: the receipt retry runner could not take the receipts left pending: %s', $e->getMessage()),
                ['exception' => $e],
            );
            return [];
        }
    }
}
