<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Waiver;

use MageMe\EUWithdrawal\Api\PerformanceReportInterface;
use MageMe\EUWithdrawal\Model\ResourceModel\Item\Item as RequestItemResource;
use MageMe\EUWithdrawal\Service\DigitalContentDetector;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Api\OrderItemRepositoryInterface;

class IntegrationPerformanceReport implements PerformanceReportInterface
{
    /**
     * Constructor.
     *
     * @param OrderItemRepositoryInterface $orderItems
     * @param DigitalContentDetector $detector
     * @param WaiverEventReader $events
     * @param PerformanceDetector $performance
     * @param RequestItemResource $requestItems
     */
    public function __construct(
        private readonly OrderItemRepositoryInterface $orderItems,
        private readonly DigitalContentDetector $detector,
        private readonly WaiverEventReader $events,
        private readonly PerformanceDetector $performance,
        private readonly RequestItemResource $requestItems,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function reportStarted(int $orderItemId): string
    {
        try {
            $item = $this->orderItems->get($orderItemId);
        } catch (NoSuchEntityException) {
            throw new NoSuchEntityException(__('The order item does not exist.'));
        }
        $orderId = (int) $item->getOrderId();
        $startedAt = $this->events->performanceStartedAt($orderId, $orderItemId);
        if ($startedAt !== null) {
            return $startedAt;
        }
        $product = $this->product($item);
        if ($product === null || !$this->detector->isPerformanceReported($product)) {
            throw new LocalizedException(
                __('This item is not set up for a start of performance reported by your integration.')
            );
        }
        $consentLineId = (int) $item->getParentItemId() ?: $orderItemId;
        if (!$this->events->hasBothConsents($orderId, $consentLineId)) {
            throw new LocalizedException(__('The customer has not given the digital content waiver for this item.'));
        }
        if ($this->events->confirmationSentAt($orderId, $consentLineId) === null) {
            throw new LocalizedException(__('The waiver confirmation email for this item has not been sent yet.'));
        }
        // Same order lock as request creation, so a request and a report never
        // both pass on the same line.
        return (string) $this->requestItems->withOrderLock($orderId, function () use ($orderId, $orderItemId, $consentLineId) {
            if ($this->requestItems->hasOpenRequestForOrderItems([$orderItemId, $consentLineId])) {
                throw new LocalizedException(
                    __('A withdrawal request already covers this item, so a start of performance can no longer be recorded for it.')
                );
            }
            $this->performance->markStarted($orderId, $orderItemId, PerformanceDetector::TRIGGER_INTEGRATION);
            return $this->events->performanceStartedAt($orderId, $orderItemId);
        });
    }

    /**
     * Whether the line waits for a start of performance from the integration.
     *
     * True for a flagged line the customer gave the waiver for and got the
     * confirmation of, while no start is recorded: until then it can be withdrawn.
     *
     * @param OrderItemInterface $item
     * @return bool
     */
    public function isAwaitingReport(OrderItemInterface $item): bool
    {
        $product = $this->product($item);
        if ($product === null || !$this->detector->isPerformanceReported($product)) {
            return false;
        }
        $orderId = (int) $item->getOrderId();
        $lineId = (int) $item->getItemId();
        $consentLineId = (int) $item->getParentItemId() ?: $lineId;
        return $this->events->hasBothConsents($orderId, $consentLineId)
            && $this->events->performanceStartedAt($orderId, $lineId) === null;
    }

    /**
     * Product of the order line, if it still exists.
     *
     * @param OrderItemInterface $item
     * @return ?ProductInterface
     */
    private function product(OrderItemInterface $item): ?ProductInterface
    {
        $product = method_exists($item, 'getProduct') ? $item->getProduct() : null;
        return $product instanceof ProductInterface ? $product : null;
    }
}
