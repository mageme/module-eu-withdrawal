<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Store;

use MageMe\EUWithdrawal\Model\ResourceModel\Request as RequestResource;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Moves the withdrawal requests of a deleted store view to a store view that still exists: the default
 * store view of the same website, else the default store view of the shop. Settings, emails and links
 * of those requests then follow the store view they were moved to.
 */
class DeletedStoreRequestMover
{
    /**
     * Constructor.
     *
     * @param RequestResource $requestResource
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly RequestResource $requestResource,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Move the requests of one deleted store view.
     *
     * @param int $deletedStoreId
     * @param int|null $websiteId the website the store view belonged to, when known
     * @return void
     */
    public function moveStore(int $deletedStoreId, ?int $websiteId): void
    {
        $target = $this->targetStoreId($websiteId);
        if ($target === null || $target === $deletedStoreId) {
            return;
        }
        $this->move($deletedStoreId, $target);
    }

    /**
     * Move the requests of every store view that no longer exists.
     *
     * @param int|null $websiteId the website whose store views were deleted, when known
     * @return void
     */
    public function moveMissing(?int $websiteId): void
    {
        $missing = $this->requestResource->findMissingStoreIds();
        if ($missing === []) {
            return;
        }
        $target = $this->targetStoreId($websiteId);
        if ($target === null) {
            return;
        }
        foreach ($missing as $storeId) {
            $this->move($storeId, $target);
        }
    }

    /**
     * Move and log.
     *
     * @param int $from
     * @param int $to
     * @return void
     */
    private function move(int $from, int $to): void
    {
        $moved = $this->requestResource->moveStore($from, $to);
        if ($moved > 0) {
            $this->logger->info(sprintf(
                'EU Withdrawal: %d withdrawal request(s) of deleted store view %d moved to store view %d.',
                $moved,
                $from,
                $to,
            ));
        }
    }

    /**
     * The default store view of the website, else the default store view of the shop.
     *
     * @param int|null $websiteId
     * @return int|null
     */
    private function targetStoreId(?int $websiteId): ?int
    {
        if ($websiteId !== null && $websiteId > 0) {
            try {
                $storeId = (int) $this->storeManager->getWebsite($websiteId)->getDefaultStore()?->getId();
                if ($storeId > 0) {
                    return $storeId;
                }
            } catch (\Magento\Framework\Exception\LocalizedException) {
                // the website is gone too: the default store view of the shop
            }
        }
        $storeId = (int) $this->storeManager->getDefaultStoreView()?->getId();

        return $storeId > 0 ? $storeId : null;
    }
}
