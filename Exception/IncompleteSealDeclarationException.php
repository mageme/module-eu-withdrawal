<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Exception;

use MageMe\EUWithdrawal\Api\PublicRefusalInterface;
use Magento\Framework\Exception\LocalizedException;

class IncompleteSealDeclarationException extends LocalizedException implements PublicRefusalInterface
{
}
