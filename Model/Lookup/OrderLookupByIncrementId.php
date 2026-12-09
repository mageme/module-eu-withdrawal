<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Lookup;

use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Load a sales_order row by its user-facing `increment_id` (the zero-padded
 * string shown in URLs and admin). `OrderRepositoryInterface::get()` expects
 * the numeric `entity_id` — passing `(int) "000000042"` silently loads the
 * wrong order (entity_id = 42) or throws NoSuchEntityException for deleted
 * rows. Use this helper anywhere the id came from a URL/form field.
 */
class OrderLookupByIncrementId
{
    public const MAX_MATCHES = 20;

    /**
     * Constructor.
     *
     * @param OrderRepositoryInterface $orderRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param StoreManagerInterface $storeManager
     * @param FilterBuilder $filterBuilder
     */
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly StoreManagerInterface $storeManager,
        private readonly FilterBuilder $filterBuilder,
    ) {
    }

    /**
     * Find, in any store of any website.
     *
     * @param string $incrementId
     * @return ?OrderInterface
     */
    public function find(string $incrementId): ?OrderInterface
    {
        return $this->query($incrementId, null, null, 1)[0] ?? null;
    }

    /**
     * Every order with this increment ID among the store views of the current website. An order of a deleted store
     * view has no store view and so no website: it is found in every website.
     *
     * Magento 2.4.4 loads every order a search finds once more through a check that refuses a signed-in
     * customer any order that is not theirs, with an error that names the order's ID, which fails the whole search.
     * When it does and a customer ID is given, the search is repeated for the orders of that customer alone, so
     * another customer's order is answered like a missing one.
     *
     * @param string $incrementId
     * @param int $limit
     * @param int|null $customerId the signed-in customer asking, or null
     * @return list<OrderInterface>
     */
    public function findAllInCurrentWebsite(
        string $incrementId,
        int $limit = self::MAX_MATCHES,
        ?int $customerId = null,
    ): array {
        $storeIds = $this->currentWebsiteStoreIds();
        if ($storeIds === []) {
            return [];
        }
        try {
            return $this->query($incrementId, $storeIds, null, $limit);
        } catch (NoSuchEntityException $e) {
            if ($customerId === null || $customerId <= 0) {
                throw $e;
            }
            try {
                return $this->query($incrementId, $storeIds, null, $limit, $customerId);
            } catch (NoSuchEntityException) {
                return [];
            }
        }
    }

    /**
     * The order with this entity ID when it also has this increment ID, in any store of any website.
     *
     * @param int $entityId
     * @param string $incrementId
     * @return ?OrderInterface
     */
    public function findByEntityId(int $entityId, string $incrementId): ?OrderInterface
    {
        return $this->query($incrementId, null, $entityId, 1)[0] ?? null;
    }

    /**
     * The order with this entity ID when it also has this increment ID and belongs to a store view of the current
     * website, or to a deleted store view.
     *
     * @param int $entityId
     * @param string $incrementId
     * @return ?OrderInterface
     */
    public function findByEntityIdInCurrentWebsite(int $entityId, string $incrementId): ?OrderInterface
    {
        $storeIds = $this->currentWebsiteStoreIds();
        return $storeIds === [] ? null : ($this->query($incrementId, $storeIds, $entityId, 1)[0] ?? null);
    }

    /**
     * Whether the order belongs to a store view of the current website, or to a deleted store view (no website).
     *
     * @param OrderInterface $order
     * @return bool
     */
    public function isInCurrentWebsite(OrderInterface $order): bool
    {
        $storeId = $order->getStoreId();
        return $storeId === null || in_array((int) $storeId, $this->currentWebsiteStoreIds(), true);
    }

    /**
     * @return list<int>
     */
    private function currentWebsiteStoreIds(): array
    {
        return array_map('intval', array_values($this->storeManager->getWebsite()->getStoreIds()));
    }

    /**
     * Orders with this increment ID, within the stores (or of a deleted store view) and with the entity ID when they
     * are given.
     *
     * @param string $incrementId
     * @param list<int>|null $storeIds
     * @param int|null $entityId
     * @param int $limit
     * @param int|null $customerId only the orders of this customer
     * @return list<OrderInterface>
     */
    private function query(string $incrementId, ?array $storeIds, ?int $entityId, int $limit, ?int $customerId = null): array
    {
        $incrementId = trim($incrementId);
        if ($incrementId === '' || $limit < 1) {
            return [];
        }

        $builder = $this->searchCriteriaBuilder->addFilter(OrderInterface::INCREMENT_ID, $incrementId);
        if ($entityId !== null) {
            $builder->addFilter(OrderInterface::ENTITY_ID, $entityId);
        }
        if ($storeIds !== null) {
            $builder->addFilters([
                $this->filterBuilder->setField(OrderInterface::STORE_ID)->setValue($storeIds)->setConditionType('in')
                    ->create(),
                $this->filterBuilder->setField(OrderInterface::STORE_ID)->setValue(true)->setConditionType('null')
                    ->create(),
            ]);
        }
        if ($customerId !== null) {
            $builder->addFilter(OrderInterface::CUSTOMER_ID, $customerId);
        }
        $criteria = $builder->setPageSize($limit)->create();

        return array_values($this->orderRepository->getList($criteria)->getItems());
    }
}
