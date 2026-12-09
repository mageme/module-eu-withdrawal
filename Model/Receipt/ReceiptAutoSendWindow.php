<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Receipt;

use MageMe\EUWithdrawal\Api\Data\RequestInterface;

/**
 * How long a receipt keeps being sent automatically: every automatic path (the receipt retry runner taking a pending,
 * a due failed_retry or an expired sending receipt, and the queue consumer sending a message) acts only while the
 * request was submitted no more than MAX_AGE_DAYS ago. An older receipt is left as it is, shown as not sent in the admin, and goes out only when staff
 * use Resend Receipt, which the window never blocks: a receipt staff resent keeps its automatic retries until it is
 * sent or fails for good.
 */
class ReceiptAutoSendWindow
{
    public const MAX_AGE_DAYS = 14;
    public const MAX_AGE_SECONDS = self::MAX_AGE_DAYS * 86400;

    /**
     * The earliest submission time, UTC, whose receipt is still sent automatically.
     *
     * @param int $now Unix time
     * @return string Y-m-d H:i:s
     */
    public static function oldestSubmittedAt(int $now): string
    {
        return gmdate('Y-m-d H:i:s', $now - self::MAX_AGE_SECONDS);
    }

    /**
     * Whether the receipt is past the window and no automatic path handles it any more: never attempted, waiting for
     * a retry, or sent by a worker whose lease expired. A receipt queued by a resend or being sent at the moment is
     * not. An anonymised request has no address to send to, so it has no unsent receipt.
     *
     * @param RequestInterface $request
     * @param int $now Unix time
     * @return bool
     */
    public static function isLeftUnsent(RequestInterface $request, int $now): bool
    {
        if ($request->getStatus() === RequestInterface::STATUS_ANONYMISED) {
            return false;
        }
        if ($request->getReceiptResendRequested()) {
            return false;
        }
        $submittedAt = strtotime($request->getSubmittedAt() . ' UTC');
        if ($submittedAt === false || $submittedAt >= $now - self::MAX_AGE_SECONDS) {
            return false;
        }
        $nextSendAt = $request->getReceiptNextSendAt();
        $due = $nextSendAt === null || (int) strtotime($nextSendAt . ' UTC') <= $now;

        return match ($request->getReceiptStatus()) {
            'pending' => $request->getReceiptSendAttempts() === 0 && $due,
            'failed_retry' => true,
            'sending' => $due,
            default => false,
        };
    }
}
