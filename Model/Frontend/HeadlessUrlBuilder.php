<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Frontend;

use MageMe\EUWithdrawal\Model\Email\WithdrawalLink;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Builds customer-email links to a headless storefront from the store view's
 * "Headless Storefront" URL templates.
 *
 * Every method returns null when its template is empty for the store view, so
 * the caller keeps its Magento storefront link. Placeholder values are
 * URL-encoded; placeholders a template does not use are ignored.
 */
class HeadlessUrlBuilder
{
    public const XML_PATH_WITHDRAWAL_PAGE_URL = 'mageme_eu_withdrawal/headless/withdrawal_page_url';
    public const XML_PATH_RECEIPT_VERIFY_URL = 'mageme_eu_withdrawal/headless/receipt_verify_url';
    public const XML_PATH_ORDER_VIEW_URL = 'mageme_eu_withdrawal/headless/order_view_url';

    /**
     * Constructor.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param OrderRepositoryInterface $orderRepository
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly OrderRepositoryInterface $orderRepository,
    ) {
    }

    /**
     * Withdrawal page link: `{order_number}`, `{token}` (empty when there is no one-click token).
     *
     * @param int $storeId
     * @param string $orderNumber
     * @param string $token
     * @return ?string
     */
    public function withdrawalPage(int $storeId, string $orderNumber, string $token = ''): ?string
    {
        return $this->fill(self::XML_PATH_WITHDRAWAL_PAGE_URL, $storeId, [
            '{order_number}' => $orderNumber,
            '{token}'        => $token,
        ]);
    }

    /**
     * Receipt verification link: `{request_id}`, `{hash}`.
     *
     * @param int $storeId
     * @param int $requestId
     * @param string $hash
     * @return ?string
     */
    public function receiptVerify(int $storeId, int $requestId, string $hash): ?string
    {
        return $this->fill(self::XML_PATH_RECEIPT_VERIFY_URL, $storeId, [
            '{request_id}' => (string) $requestId,
            '{hash}'       => $hash,
        ]);
    }

    /**
     * Order page link for an account holder: `{order_id}`, `{order_number}`.
     *
     * @param int $storeId
     * @param int $orderEntityId
     * @param string $orderNumber
     * @return ?string
     */
    public function orderView(int $storeId, int $orderEntityId, string $orderNumber): ?string
    {
        return $this->fill(self::XML_PATH_ORDER_VIEW_URL, $storeId, [
            '{order_id}'     => (string) $orderEntityId,
            '{order_number}' => $orderNumber,
        ]);
    }

    /**
     * Withdrawal page link for an order known only by its entity id; the order is read only when the template is set.
     * The link is personal when the template places a non-empty token in it.
     *
     * @param int $storeId
     * @param int $orderEntityId
     * @param string $token
     * @return ?WithdrawalLink
     */
    public function withdrawalPageForOrder(int $storeId, int $orderEntityId, string $token = ''): ?WithdrawalLink
    {
        $template = $this->template(self::XML_PATH_WITHDRAWAL_PAGE_URL, $storeId);
        if ($template === '') {
            return null;
        }
        return new WithdrawalLink(
            (string) $this->withdrawalPage($storeId, $this->orderNumber($orderEntityId), $token),
            $token !== '' && str_contains($template, '{token}'),
        );
    }

    /**
     * Whether the Withdrawal Page URL template of the store view places the one-click token in the link; null when
     * the store view has no template, so the Magento storefront link is used.
     *
     * @param int $storeId
     * @return ?bool
     */
    public function withdrawalPageCarriesToken(int $storeId): ?bool
    {
        $template = $this->template(self::XML_PATH_WITHDRAWAL_PAGE_URL, $storeId);
        return $template === '' ? null : str_contains($template, '{token}');
    }

    /**
     * Order page link for an order known only by its entity id; the order is read only when the template is set.
     *
     * @param int $storeId
     * @param int $orderEntityId
     * @return ?string
     */
    public function orderViewForOrder(int $storeId, int $orderEntityId): ?string
    {
        if ($this->template(self::XML_PATH_ORDER_VIEW_URL, $storeId) === '') {
            return null;
        }
        return $this->orderView($storeId, $orderEntityId, $this->orderNumber($orderEntityId));
    }

    /**
     * @param string $path
     * @param int $storeId
     * @param array<string, string> $values
     * @return ?string
     */
    private function fill(string $path, int $storeId, array $values): ?string
    {
        $template = $this->template($path, $storeId);
        if ($template === '') {
            return null;
        }
        return strtr($template, array_map('rawurlencode', $values));
    }

    /**
     * @param string $path
     * @param int $storeId
     * @return string
     */
    private function template(string $path, int $storeId): string
    {
        return trim((string) $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId));
    }

    /**
     * @param int $orderEntityId
     * @return string Empty when the order no longer exists
     */
    private function orderNumber(int $orderEntityId): string
    {
        try {
            return (string) $this->orderRepository->get($orderEntityId)->getIncrementId();
        } catch (NoSuchEntityException) {
            return '';
        }
    }
}
