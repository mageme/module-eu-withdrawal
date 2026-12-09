<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Setup\Patch\Data;

use MageMe\EUWithdrawal\Service\DigitalContentDetector;
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Eav\Model\Entity\Attribute\Source\Boolean;
use Magento\Eav\Setup\EavSetup;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Product flag for digital items whose start of performance the store's own
 * system reports through the API: only such items, besides downloadable
 * products, get the Art. 16(m) waiver step.
 */
class AddPerformanceReportedAttribute implements DataPatchInterface
{
    private const GROUP = 'EU Withdrawal Compliance';

    /**
     * Constructor.
     *
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param EavSetupFactory $eavSetupFactory
     */
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly EavSetupFactory $eavSetupFactory,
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
        /** @var EavSetup $eavSetup */
        $eavSetup = $this->eavSetupFactory->create(['setup' => $this->moduleDataSetup]);
        $eavSetup->addAttribute(
            Product::ENTITY,
            DigitalContentDetector::ATTR_PERFORMANCE_REPORTED,
            [
                'type'     => 'int',
                'backend'  => '',
                'frontend' => '',
                'label'    => 'Start of Performance Reported by Integration (Art. 16(m))',
                'input'    => 'boolean',
                'class'    => '',
                'source'   => Boolean::class,
                'global'   => ScopedAttributeInterface::SCOPE_GLOBAL,
                'visible'  => true,
                'required' => false,
                'user_defined' => true,
                'default'  => 0,
                'searchable' => false,
                'filterable' => false,
                'comparable' => false,
                'visible_on_front' => false,
                'used_in_product_listing' => true,
                'unique'   => false,
                'group'    => self::GROUP,
            ],
        );
        return $this;
    }
}
