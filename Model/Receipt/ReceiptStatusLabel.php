<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Receipt;

class ReceiptStatusLabel
{
    /**
     * Admin-facing label for a receipt status; a value outside the known set is shown as it is stored, humanised.
     *
     * @param string $receiptStatus
     * @return string
     */
    public static function labelFor(string $receiptStatus): string
    {
        return (string) match ($receiptStatus) {
            'pending' => __('Pending'),
            'sending' => __('Sending'),
            'sent' => __('Sent'),
            'failed_retry' => __('Failed Retry'),
            'failed_permanent' => __('Failed Permanent'),
            default => ucwords(str_replace('_', ' ', $receiptStatus)),
        };
    }
}
