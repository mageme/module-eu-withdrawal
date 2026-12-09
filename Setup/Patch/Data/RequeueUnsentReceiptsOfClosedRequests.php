<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Setup\Patch\Data;

use MageMe\EUWithdrawal\Model\ResourceModel\Request as RequestResource;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Queues the receipts of requests denied or cancelled before their receipt went out, when the request was
 * submitted in the last 14 days (see ReceiptAutoSendWindow). Older ones stay unsent and show as Not Sent on the
 * request page.
 */
class RequeueUnsentReceiptsOfClosedRequests implements DataPatchInterface
{
    /**
     * Constructor.
     *
     * @param RequestResource $requestResource
     */
    public function __construct(private readonly RequestResource $requestResource)
    {
    }

    /**
     * Get dependencies.
     *
     * @return array
     */
    public static function getDependencies(): array
    {
        return [];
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
        $this->requestResource->requeueUnsentReceiptsOfClosedRequests();

        return $this;
    }
}
