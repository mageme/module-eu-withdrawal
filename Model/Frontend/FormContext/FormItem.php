<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Frontend\FormContext;

/**
 * One returnable line of the withdrawal form, as the item selector shows it.
 */
class FormItem
{
    /**
     * @param int $orderItemId
     * @param ?int $parentItemId Bundle parent of a component returned on its own; null otherwise.
     * @param string $sku SKU shown to the customer (a bundle shows its own product SKU).
     * @param string $name
     * @param string $optionSummary Comma-joined selected option values, or ''.
     * @param int $purchasedQty
     * @param int $remainingQty
     * @param int $pendingQty Held by requests awaiting review.
     * @param int $withdrawnQty
     * @param float $unitPrice Gross per-unit refund.
     * @param bool $eligible
     * @param ?string $exclusionCode ExclusionReason code.
     * @param ?string $exclusionLabel
     * @param string $sealKind 'none', 'hygiene' or 'av'; set on eligible lines only.
     * @param ?int $sealSubjectItemId Order item the seal answer is keyed by.
     * @param array<int, array{sku: string, name: string, qty: float}> $bundleComponents
     */
    public function __construct(
        public readonly int $orderItemId,
        public readonly ?int $parentItemId,
        public readonly string $sku,
        public readonly string $name,
        public readonly string $optionSummary,
        public readonly int $purchasedQty,
        public readonly int $remainingQty,
        public readonly int $pendingQty,
        public readonly int $withdrawnQty,
        public readonly float $unitPrice,
        public readonly bool $eligible,
        public readonly ?string $exclusionCode,
        public readonly ?string $exclusionLabel,
        public readonly string $sealKind,
        public readonly ?int $sealSubjectItemId,
        public readonly array $bundleComponents,
    ) {
    }
}
