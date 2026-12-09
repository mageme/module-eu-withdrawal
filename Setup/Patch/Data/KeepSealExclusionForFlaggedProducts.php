<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Setup\Patch\Data;

use MageMe\EUWithdrawal\Model\Rule\Preset\SealedAVPreset;
use MageMe\EUWithdrawal\Model\Rule\Preset\SealedHygienePreset;
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Turns the Art. 16(e) / 16(i) preset on when the catalog already has products with the
 * matching seal flag and the preset was never saved at Default Config. Before 1.2.1 the
 * flag alone excluded an opened item and the preset had no effect; from 1.2.1 the preset
 * decides. A saved value, at any scope, is the merchant's choice and is left as it is.
 */
class KeepSealExclusionForFlaggedProducts implements DataPatchInterface
{
    private const TABLE_CONFIG = 'core_config_data';
    private const TABLE_PRODUCT_INT = 'catalog_product_entity_int';

    /** attribute code => preset config path */
    private const PRESETS = [
        SealedHygienePreset::ATTRIBUTE => SealedHygienePreset::CONFIG_PATH,
        SealedAVPreset::ATTRIBUTE => SealedAVPreset::CONFIG_PATH,
    ];

    /**
     * Constructor.
     *
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param EavConfig $eavConfig
     */
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly EavConfig $eavConfig,
    ) {
    }

    /**
     * Get dependencies.
     *
     * @return array
     */
    public static function getDependencies(): array
    {
        return [AddWithdrawalProductAttributes::class];
    }

    /**
     * Get aliases.
     *
     * @return array
     */
    public function getAliases(): array
    {
        return [];
    }

    /**
     * Apply.
     *
     * @return self
     */
    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $configTable = $this->moduleDataSetup->getTable(self::TABLE_CONFIG);
        $intTable = $this->moduleDataSetup->getTable(self::TABLE_PRODUCT_INT);

        foreach (self::PRESETS as $attributeCode => $path) {
            $attributeId = (int) $this->eavConfig->getAttribute(Product::ENTITY, $attributeCode)->getAttributeId();
            if ($attributeId === 0) {
                continue;
            }
            $flagged = $connection->fetchOne(
                $connection->select()
                    ->from($intTable, ['value'])
                    ->where('attribute_id = ?', $attributeId)
                    ->where('value = ?', 1)
                    ->limit(1),
            );
            if ($flagged === false) {
                continue;
            }
            $saved = $connection->fetchOne(
                $connection->select()
                    ->from($configTable, ['config_id'])
                    ->where('scope = ?', 'default')
                    ->where('scope_id = ?', 0)
                    ->where('path = ?', $path),
            );
            if ($saved !== false) {
                continue;
            }
            $connection->insert(
                $configTable,
                ['scope' => 'default', 'scope_id' => 0, 'path' => $path, 'value' => '1'],
            );
        }

        return $this;
    }
}
