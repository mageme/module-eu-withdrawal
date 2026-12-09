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
 * An order with digital items is refused because the customer's waiver for them is missing or outdated.
 * The message is meant for the customer.
 */
class OrderWaiverIncompleteException extends LocalizedException implements PublicRefusalInterface
{
}
