<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Api;

/**
 * Marks an exception whose message is written for the shopper and may be shown to the shopper over the REST and
 * GraphQL APIs as it is. An add-on that refuses a withdrawal on purpose throws a class that implements it (or
 * {@see \MageMe\EUWithdrawal\Exception\PublicRefusalException}); every other exception that reaches the GraphQL API
 * is answered with one generic error, because its message can name orders, addresses, paths or servers.
 *
 * @api
 */
interface PublicRefusalInterface
{
}
