<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Seal;

use MageMe\EUWithdrawal\Api\Seal\SealKindResolverInterface;
use MageMe\EUWithdrawal\Model\Rule\Preset\SealedAVPreset;
use MageMe\EUWithdrawal\Model\Rule\Preset\SealedHygienePreset;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\ScopeInterface;

/**
 * A product counts as sealed only when its seal flag is set and the matching
 * Art. 16(e) / 16(i) preset is enabled for the order's store view.
 */
class SealKindResolver implements SealKindResolverInterface
{
    /** @var array<string, SealKind> */
    private array $cache = [];

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ScopeConfigInterface $scopeConfig,
    ) {
    }

    public function resolve(int $productId, int $storeId): SealKind
    {
        $key = $productId . ':' . $storeId;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        try {
            $product = $this->productRepository->getById($productId, false, $storeId, false);
        } catch (NoSuchEntityException) {
            return $this->cache[$key] = SealKind::NONE;
        }
        return $this->cache[$key] = $this->fromProduct($product, $storeId);
    }

    private function fromProduct(ProductInterface $product, int $storeId): SealKind
    {
        if ($this->flag($product, SealedHygienePreset::ATTRIBUTE)
            && $this->presetOn(SealedHygienePreset::CONFIG_PATH, $storeId)) {
            return SealKind::HYGIENE;
        }
        if ($this->flag($product, SealedAVPreset::ATTRIBUTE)
            && $this->presetOn(SealedAVPreset::CONFIG_PATH, $storeId)) {
            return SealKind::AV;
        }
        return SealKind::NONE;
    }

    private function presetOn(string $path, int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId);
    }

    private function flag(ProductInterface $product, string $code): bool
    {
        $attr = $product->getCustomAttribute($code);
        return $attr !== null && (int) $attr->getValue() === 1;
    }
}
