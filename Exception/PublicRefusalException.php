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
 * A refusal of a shopper's withdrawal step whose message is meant for the shopper: the REST API answers it with the
 * message, the GraphQL API relays the message as an input error.
 *
 * @api
 */
class PublicRefusalException extends LocalizedException implements PublicRefusalInterface
{
}
