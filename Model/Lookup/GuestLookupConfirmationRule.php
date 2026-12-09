<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Lookup;

use MageMe\EUWithdrawal\Api\Lookup\GuestLookupConfirmationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Whether the email confirmation of the guest lookup applies: always while the current website requires it, and for
 * an order of a deleted store view (no store view, so every website finds it) while any website of the installation
 * requires it. Configuration is read only when the answer depends on it, and an order only when its store view does.
 */
class GuestLookupConfirmationRule
{
    /**
     * Constructor.
     *
     * @param GuestLookupConfirmationInterface $confirmation
     * @param OrderRepositoryInterface $orderRepository
     */
    public function __construct(
        private readonly GuestLookupConfirmationInterface $confirmation,
        private readonly OrderRepositoryInterface $orderRepository,
    ) {
    }

    /**
     * For a lookup whose order number found these orders, whatever the email.
     *
     * @param list<OrderInterface> $candidates
     * @return bool
     */
    public function appliesToLookup(array $candidates): bool
    {
        if ($this->confirmation->isRequired()) {
            return true;
        }
        foreach ($candidates as $order) {
            if ($this->isOfDeletedStoreView($order)) {
                return $this->confirmation->isRequiredOnAnyWebsite();
            }
        }
        return false;
    }

    /**
     * For an order the guest's session verified by number and email earlier.
     *
     * An order that cannot be read counts as one of a deleted store view.
     *
     * @param int $orderEntityId
     * @return bool
     */
    public function appliesToVerifiedOrder(int $orderEntityId): bool
    {
        if ($this->confirmation->isRequired()) {
            return true;
        }
        if (!$this->confirmation->isRequiredOnAnyWebsite()) {
            return false;
        }
        try {
            return $this->isOfDeletedStoreView($this->orderRepository->get($orderEntityId));
        } catch (LocalizedException) {
            return true;
        }
    }

    /**
     * Magento clears the store view of the orders of a store view that is deleted.
     *
     * @param OrderInterface $order
     * @return bool
     */
    private function isOfDeletedStoreView(OrderInterface $order): bool
    {
        return $order->getStoreId() === null;
    }
}
