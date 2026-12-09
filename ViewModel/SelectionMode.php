<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\ViewModel;

use MageMe\EUWithdrawal\Block\Withdraw\ItemSelector;
use MageMe\EUWithdrawal\Model\Frontend\SelectionModeConfig;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Framework\View\LayoutInterface;

class SelectionMode implements ArgumentInterface
{
    public function __construct(
        private readonly SelectionModeConfig $config,
        private readonly LayoutInterface $layout,
    ) {
    }

    /**
     * Selection mode of the store of the order the page's item selector shows, or of the current
     * store on pages without one.
     */
    public function isFullOrderMode(): bool
    {
        $selector = $this->layout->getBlock(ItemSelector::LAYOUT_NAME);
        return $this->config->isFullOrderMode(
            $selector instanceof ItemSelector ? $selector->getOrderStoreId() : null,
        );
    }
}
