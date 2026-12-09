<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Frontend;

use MageMe\EUWithdrawal\Block\Withdraw\ProductThumbnail;
use MageMe\EUWithdrawal\Model\Frontend\Dto\EligibleOrderSummary;
use MageMe\EUWithdrawal\Model\Period\DeliveryDateResolver;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;

/**
 * Builds the order-picker row of an order offered for withdrawal.
 */
class EligibleOrderSummaryBuilder
{
    public const THUMBNAIL_LIMIT = 3;

    /**
     * Constructor.
     *
     * @param ProductThumbnail $thumbnail
     * @param DeliveryDateResolver $deliveryDate
     */
    public function __construct(
        private readonly ProductThumbnail $thumbnail,
        private readonly DeliveryDateResolver $deliveryDate,
    ) {
    }

    /**
     * Build.
     *
     * @param OrderInterface $order
     * @return EligibleOrderSummary
     */
    public function build(OrderInterface $order): EligibleOrderSummary
    {
        $items = $this->lines($order);
        $thumbnails = [];
        foreach (array_slice($items, 0, self::THUMBNAIL_LIMIT) as $item) {
            $thumbnails[] = $this->thumbnail->urlFor($item);
        }
        return new EligibleOrderSummary(
            orderEntityId: (int) $order->getEntityId(),
            orderNumber: (string) $order->getIncrementId(),
            placedAt: (string) $order->getCreatedAt(),
            deliveredAt: $this->deliveryDate->resolve($order),
            grandTotal: (float) $order->getGrandTotal(),
            currency: (string) $order->getOrderCurrencyCode(),
            itemCount: count($items),
            thumbnails: $thumbnails,
        );
    }

    /**
     * Parent-level lines only. For configurable purchases Magento writes two rows to
     * sales_order_item (the configurable parent + the simple child with parent_item_id set);
     * the child would count, and show, as a duplicate. Dropping rows with a non-null
     * parent_item_id keeps one line per item the customer actually bought.
     *
     * @param OrderInterface $order
     * @return OrderItemInterface[]
     */
    public function lines(OrderInterface $order): array
    {
        $items = $order->getItems();
        if ($items === null) {
            return [];
        }
        $all = is_array($items) ? $items : iterator_to_array($items);
        return array_values(array_filter(
            $all,
            static fn (OrderItemInterface $i): bool => $i->getParentItemId() === null,
        ));
    }
}
