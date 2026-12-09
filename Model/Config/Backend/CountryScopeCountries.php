<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

/**
 * Offer Withdrawal For Countries. While Restrict by Country is off the list is hidden, so an empty list
 * from the form keeps what is stored; while it is on, an empty list is refused.
 */
class CountryScopeCountries extends Value
{
    public const XML_ENABLED = 'mageme_eu_withdrawal/scope/country_scope_enabled';
    private const FIELD_ENABLED = 'country_scope_enabled';

    /**
     * Before save.
     *
     * @return self
     * @throws LocalizedException
     */
    public function beforeSave(): self
    {
        $value = $this->getValue();
        $empty = $value === null || $value === '' || $value === [] || $value === [''];
        if (!$empty) {
            return parent::beforeSave();
        }
        if ($this->isRestrictOn()) {
            throw new LocalizedException(
                __('Select at least one country in Offer Withdrawal For Countries, or turn off Restrict by Country.')
            );
        }
        $this->_dataSaveAllowed = false;

        return $this;
    }

    /**
     * Restrict by Country as sent with this save, else as stored for this scope.
     *
     * @return bool
     */
    private function isRestrictOn(): bool
    {
        $sent = $this->getFieldsetDataValue(self::FIELD_ENABLED);
        if ($sent !== null) {
            return (bool) (int) $sent;
        }

        return (bool) (int) $this->_config->getValue(self::XML_ENABLED, $this->getScope() ?: 'default', $this->getScopeCode());
    }
}
