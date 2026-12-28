<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Request;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * The name and receipt address a withdrawal statement is filed under (§ 356a(2) BGB, Art. 11a(2)):
 * the account of a logged-in customer for the account's orders, otherwise the verified order. The review step shows exactly
 * what the finalize controller stores. A caller that knows the filer explicitly — a customer id or a
 * verified order — uses forCustomer() / forOrder(), which do not read the session.
 */
class StatementIdentityResolver
{
    public function __construct(
        private readonly CustomerSession $customerSession,
        private readonly CustomerRepositoryInterface $customerRepository,
    ) {
    }

    /**
     * @return array{name: string, email: string}
     */
    public function resolve(?OrderInterface $order): array
    {
        $isGuestOrder = $order !== null && (int) $order->getCustomerId() === 0;
        if ($this->customerSession->isLoggedIn() && !$isGuestOrder) {
            $customer = $this->customerSession->getCustomer();
            return [
                'name' => trim(($customer->getFirstname() ?? '') . ' ' . ($customer->getLastname() ?? '')),
                'email' => (string) $customer->getEmail(),
            ];
        }
        if ($order === null) {
            return ['name' => '', 'email' => ''];
        }
        return $this->forOrder($order);
    }

    /**
     * The account of the customer with this id; empty when there is no such account.
     *
     * @return array{name: string, email: string}
     */
    public function forCustomer(int $customerId): array
    {
        try {
            $customer = $this->customerRepository->getById($customerId);
        } catch (LocalizedException) {
            return ['name' => '', 'email' => ''];
        }
        return [
            'name' => trim(($customer->getFirstname() ?? '') . ' ' . ($customer->getLastname() ?? '')),
            'email' => (string) $customer->getEmail(),
        ];
    }

    /**
     * The customer named on the order.
     *
     * @return array{name: string, email: string}
     */
    public function forOrder(OrderInterface $order): array
    {
        return [
            'name' => trim(($order->getCustomerFirstname() ?? '') . ' ' . ($order->getCustomerLastname() ?? '')),
            'email' => (string) $order->getCustomerEmail(),
        ];
    }
}
