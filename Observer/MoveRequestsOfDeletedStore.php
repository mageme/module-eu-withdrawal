<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Observer;

use MageMe\EUWithdrawal\Model\Store\DeletedStoreRequestMover;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\Group;
use Magento\Store\Model\Store;
use Magento\Store\Model\Website;

/**
 * When a store view, a store or a website is deleted, its withdrawal requests move to a store view that
 * still exists.
 */
class MoveRequestsOfDeletedStore implements ObserverInterface
{
    /**
     * Constructor.
     *
     * @param DeletedStoreRequestMover $mover
     */
    public function __construct(private readonly DeletedStoreRequestMover $mover)
    {
    }

    /**
     * Execute.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $store = $event->getData('store');
        if ($store instanceof Store) {
            $this->mover->moveStore((int) $store->getId(), (int) $store->getWebsiteId());
            return;
        }
        $group = $event->getData('group');
        if ($group instanceof Group) {
            $this->mover->moveMissing((int) $group->getWebsiteId());
            return;
        }
        if ($event->getData('website') instanceof Website) {
            $this->mover->moveMissing(null);
        }
    }
}
