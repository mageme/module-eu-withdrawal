<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Request\Exception;

use MageMe\EUWithdrawal\Api\PublicRefusalInterface;
use Magento\Framework\Exception\LocalizedException;

/**
 * The caller may see the request, but its status no longer allows a self-cancel.
 */
class RequestNotCancellableException extends LocalizedException implements PublicRefusalInterface
{
    /**
     * Constructor.
     *
     * @param int $orderEntityId Order the request belongs to.
     */
    public function __construct(private readonly int $orderEntityId)
    {
        parent::__construct(__('This withdrawal can no longer be cancelled online. Contact us if you need help.'));
    }

    /**
     * Order the request belongs to.
     *
     * @return int
     */
    public function getOrderEntityId(): int
    {
        return $this->orderEntityId;
    }
}
