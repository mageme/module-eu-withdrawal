<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Exception;

use MageMe\EUWithdrawal\Api\PublicRefusalInterface;
use Magento\Framework\Exception\LocalizedException;

/**
 * The submission budget for the visitor's IP address is used up; no request was created.
 */
class TooManyAttemptsException extends LocalizedException implements PublicRefusalInterface
{
    public function __construct()
    {
        parent::__construct(__('Too many attempts from your connection. Please try again later or contact us.'));
    }
}
