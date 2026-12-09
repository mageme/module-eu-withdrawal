<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Observer;

use MageMe\EUWithdrawal\Api\Data\EligibilityResultInterface;
use MageMe\EUWithdrawal\Model\EligibilitySnapshot;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Psr\Log\LoggerInterface;

class SaveEligibilitySnapshot implements ObserverInterface
{
    /**
     * Constructor.
     *
     * @param EligibilitySnapshot $snapshot
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly EligibilitySnapshot $snapshot,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Store the eligibility snapshot of a filed request. The request is already committed, so a failure here is
     * logged with the request ID and leaves the other observers of the event to run.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $result = $observer->getEvent()->getData('eligibility_result');
        if (!$result instanceof EligibilityResultInterface) {
            return;
        }
        $requestId = (int) $observer->getEvent()->getData('request_id');
        $orderId = (int) $observer->getEvent()->getData('order_id');

        $orderItems = $observer->getEvent()->getData('order_items');
        $orderItems = is_array($orderItems)
            ? array_values(array_filter(
                $orderItems,
                static fn ($item): bool => $item instanceof OrderItemInterface,
            ))
            : [];

        $submittedAt = $observer->getEvent()->getData('submitted_at');
        if (!$submittedAt instanceof \DateTimeImmutable) {
            $submittedAt = new \DateTimeImmutable();
        }

        try {
            $this->snapshot->persist($requestId, $orderId, $result, $orderItems, $submittedAt);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('EUWithdrawal: the eligibility snapshot of request %d could not be saved: %s', $requestId, $e->getMessage()),
                ['exception' => $e],
            );
        }
    }
}
