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
 * An address template of the Headless Storefront group. It goes into customer emails as a link, so it is saved only
 * as an http:// or https:// address with a host, or empty to keep the Magento page.
 */
class HeadlessUrlTemplate extends Value
{
    private const ADDRESS_PATTERN = '~^https?://[^\s/?#]+\S*$~i';

    /**
     * Before save.
     *
     * @return self
     * @throws LocalizedException
     */
    public function beforeSave(): self
    {
        $value = trim((string) $this->getValue());
        if ($value !== '' && preg_match(self::ADDRESS_PATTERN, $value) !== 1) {
            throw new LocalizedException(
                __('%1 must be a web address that starts with http:// or https://.', $this->fieldLabel())
            );
        }

        return parent::beforeSave();
    }

    /**
     * Label of the field as the form sends it, else its config path.
     *
     * @return string
     */
    private function fieldLabel(): string
    {
        $label = (string) ($this->getData('field_config')['label'] ?? '');

        return $label !== '' ? (string) __($label) : (string) $this->getPath();
    }
}
