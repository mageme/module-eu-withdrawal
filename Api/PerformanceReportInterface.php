<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Api;

/**
 * Art. 16(m): the store's own system reports that performance of a digital item
 * has started, for products flagged "Start of Performance Reported by Integration".
 *
 * @api
 */
interface PerformanceReportInterface
{
    /**
     * Record that performance of the order line has started; returns when (UTC).
     *
     * The time is the server's. A line that already started keeps its first
     * start. Refused when the product is not flagged for integration reports,
     * the customer gave no waiver for it, the waiver confirmation email has not
     * been sent, or a withdrawal request already covers the line.
     *
     * @param int $orderItemId
     * @return string
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function reportStarted(int $orderItemId): string;
}
