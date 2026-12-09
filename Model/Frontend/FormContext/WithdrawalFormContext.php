<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Frontend\FormContext;

/**
 * Everything the item-selection step shows for one order.
 */
class WithdrawalFormContext
{
    /**
     * @param int $orderEntityId
     * @param string $orderNumber
     * @param int $storeId
     * @param string $currency Order currency code.
     * @param string $placedAt Order creation time, UTC, as stored.
     * @param ?string $deliveredAt Delivery time, UTC, as stored; null while awaiting delivery.
     * @param bool $awaitingDelivery
     * @param ?string $deadlineIsoUtc
     * @param int $periodDays
     * @param ?string $blockingReason PerOrderEligibility reason refusing the whole order, or null.
     * @param bool $fullOrderMode
     * @param FormItem[] $items
     * @param array<string, string> $reasons Reason code => label.
     * @param bool $otherReasonEnabled
     * @param string $returnShippingNotice
     * @param string $returnPolicyUrl
     * @param string $refundPolicyText
     * @param bool $taxInclDisplay
     * @param bool $taxLineHidden Whether the VAT row of the refund summary folds away.
     * @param array<int, string[]> $pendingRequests Order item id => increment ids of pending requests.
     */
    public function __construct(
        public readonly int $orderEntityId,
        public readonly string $orderNumber,
        public readonly int $storeId,
        public readonly string $currency,
        public readonly string $placedAt,
        public readonly ?string $deliveredAt,
        public readonly bool $awaitingDelivery,
        public readonly ?string $deadlineIsoUtc,
        public readonly int $periodDays,
        public readonly ?string $blockingReason,
        public readonly bool $fullOrderMode,
        public readonly array $items,
        public readonly array $reasons,
        public readonly bool $otherReasonEnabled,
        public readonly string $returnShippingNotice,
        public readonly string $returnPolicyUrl,
        public readonly string $refundPolicyText,
        public readonly bool $taxInclDisplay,
        public readonly bool $taxLineHidden,
        public readonly array $pendingRequests,
    ) {
    }
}
