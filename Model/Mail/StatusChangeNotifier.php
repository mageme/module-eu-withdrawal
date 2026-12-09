<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Mail;

use MageMe\EUWithdrawal\Api\Data\RequestInterface;
use MageMe\EUWithdrawal\Block\Email\ItemsTableFactory;
use MageMe\EUWithdrawal\Block\Email\LayoutFactory;
use MageMe\EUWithdrawal\Model\Email\WithdrawalLink;
use MageMe\EUWithdrawal\Model\Frontend\HeadlessUrlBuilder;
use MageMe\EUWithdrawal\Model\Frontend\PeriodDaysConfigReader;
use MageMe\EUWithdrawal\Model\Frontend\RouteResolver;
use MageMe\EUWithdrawal\Model\Receipt\ReceiptBuilder;
use Magento\Framework\App\Area;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends a customer-facing email when the withdrawal request transitions to a
 * customer-visible state (approved / denied / cancelled). Synchronous: failure
 * is logged and swallowed (no DLQ, no retry — these are UX courtesy, not the
 * Art. 11a(4) durable-medium receipt which has its own queued pipeline).
 *
 * The discriminator between admin-cancel and customer-self-cancel is the
 * `admin_id` value in the StatusMachine context: customer-side `Cancel`
 * controller passes `'admin_id' => 'customer-self'` (sentinel); any other
 * value (typically the admin user numeric id) is treated as merchant-side.
 * The same context key doubles as the auto-approval discriminator: the Pro
 * auto-approve engine passes `'admin_id' => 'system:auto-approve'`, exposed
 * to the approved-email template as the `auto_approved` var.
 */
class StatusChangeNotifier
{
    public const ACTOR_CUSTOMER_SELF = 'customer-self';
    public const ACTOR_SYSTEM_AUTO_APPROVE = 'system:auto-approve';

    /**
     * Constructor.
     *
     * @param TransportBuilder $transportBuilder
     * @param LayoutFactory $layoutFactory
     * @param ItemsTableFactory $itemsTableFactory
     * @param ReceiptBuilder $receiptBuilder
     * @param OrderRepositoryInterface $orderRepository
     * @param StoreManagerInterface $storeManager
     * @param MailScope $mailScope
     * @param EmailDataResolver $emailData
     * @param EmailConfig $emailConfig
     * @param LoggerInterface $logger
     * @param RouteResolver $routeResolver
     * @param CustomerViewUrlResolver $customerViewUrl
     * @param PeriodDaysConfigReader $periodDays
     * @param HeadlessUrlBuilder $headlessUrl
     */
    public function __construct(
        private readonly TransportBuilder $transportBuilder,
        private readonly LayoutFactory $layoutFactory,
        private readonly ItemsTableFactory $itemsTableFactory,
        private readonly ReceiptBuilder $receiptBuilder,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly MailScope $mailScope,
        private readonly EmailDataResolver $emailData,
        private readonly EmailConfig $emailConfig,
        private readonly LoggerInterface $logger,
        private readonly RouteResolver $routeResolver,
        private readonly CustomerViewUrlResolver $customerViewUrl,
        private readonly PeriodDaysConfigReader $periodDays,
        private readonly HeadlessUrlBuilder $headlessUrl,
    ) {
    }

    /**
     * @param array<string, mixed> $context  StatusMachine event payload
     */
    public function sendForTransition(
        RequestInterface $request,
        string $from,
        string $to,
        array $context,
    ): void {
        $type = $this->resolveType($to, $context);
        if ($type === null) {
            return;
        }
        if ((string) $request->getCustomerEmail() === '') {
            return;
        }

        $storeId = $this->resolveStoreId($request);

        if (!$this->emailConfig->isEnabled($type, $storeId)) {
            return;
        }
        $template = $this->emailConfig->getTemplate($type, $storeId);
        if ($template === '') {
            return;
        }

        try {
            $this->mailScope->send(
                $storeId,
                (string) $request->getLocale(),
                fn (): TransportInterface => $this->buildTransport($request, $context, $storeId, $type, $template),
            );
        } catch (\Throwable $e) {
            $this->logger->warning(
                'EUWithdrawal status-change notification failed: ' . $e->getMessage(),
                [
                    'request_id' => $request->getRequestId(),
                    'to'         => $to,
                    'template'   => $template,
                ],
            );
        }
    }

    /**
     * Build the email in the request's store scope.
     *
     * @param RequestInterface $request
     * @param array $context
     * @param int $storeId
     * @param string $type
     * @param string $template
     * @return TransportInterface
     */
    private function buildTransport(
        RequestInterface $request,
        array $context,
        int $storeId,
        string $type,
        string $template,
    ): TransportInterface {
        $vars = $this->buildVars($request, $context, $storeId, $type);

        $this->transportBuilder
            ->setTemplateIdentifier($template)
            ->setTemplateOptions([
                'area'  => Area::AREA_FRONTEND,
                'store' => $storeId,
            ])
            ->setTemplateVars($vars)
            ->setFromByScope('support', $storeId)
            ->addTo((string) $request->getCustomerEmail());

        foreach ($this->emailConfig->getBccList($type, $storeId) as $bcc) {
            $this->transportBuilder->addBcc($bcc);
        }

        return $this->transportBuilder->getTransport();
    }

    /**
     * @param array<string, mixed> $context
     */
    private function resolveType(string $to, array $context): ?string
    {
        if ($to === RequestInterface::STATUS_APPROVED) {
            return EmailConfig::TYPE_APPROVED;
        }
        if ($to === RequestInterface::STATUS_DENIED) {
            return EmailConfig::TYPE_DENIED;
        }
        if ($to === RequestInterface::STATUS_CANCELLED) {
            $actor = (string) ($context['admin_id'] ?? '');
            return $actor === self::ACTOR_CUSTOMER_SELF
                ? EmailConfig::TYPE_CANCELLED_SELF
                : EmailConfig::TYPE_CANCELLED_ADMIN;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function buildVars(RequestInterface $request, array $context, int $storeId, string $type): array
    {
        $layout = $this->layoutFactory->create();
        $layout->setData('store_id', $storeId);
        $layout->setData(
            'disclaimer',
            (string) __('This email is a notification about your withdrawal request.'),
        );

        $dto = null;
        try {
            $dto = $this->receiptBuilder->build((int) $request->getRequestId());
        } catch (\Throwable) {
            // Receipt may be unavailable for some rows; degrade gracefully.
        }

        $store = $this->storeManager->getStore($storeId);
        $baseUrl = rtrim($store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $store->isFrontUrlSecure() ?: null), '/');

        $itemsTable = $this->itemsTableFactory->create();
        $itemsTable->setData('store_id', $storeId);
        $itemsTable->setData('current_status', (string) $request->getStatus());
        $itemsHtml = $itemsTable->renderForRequest((int) $request->getRequestId());

        $orderId = (int) $request->getOrderId();
        $orderCurrency = null;
        $orderNumber = '';
        try {
            if ($orderId > 0) {
                $order = $this->orderRepository->get($orderId);
                $orderCurrency = (string) $order->getOrderCurrencyCode();
                $orderNumber = (string) $order->getIncrementId();
            }
        } catch (\Throwable) {
            // ignore — formatPrice falls back to store currency
        }

        // CTA target depends on email type (a headless storefront URL replaces the Magento page when set):
        //  - approved          → order page (registered) / withdrawal entry (guest)
        //  - cancelled_admin   → /withdraw-contract/ ("Submit a new request"); headless: Withdrawal Page URL, no token
        //  - cancelled_self    → /sales/order/history/ ("Back to my orders"); headless: Order View URL
        //  - other             → order page (closest thing to "your request")
        $isAccountHolder = ((int) $request->getCustomerId()) > 0;
        $viewLink = match (true) {
            $type === EmailConfig::TYPE_CANCELLED_ADMIN => new WithdrawalLink(
                $this->headlessUrl->withdrawalPage($storeId, $orderNumber)
                    ?? $this->routeResolver->rewriteCanonical(
                        $baseUrl . '/' . RouteResolver::CANONICAL_FRONT_NAME . '/',
                        $storeId,
                    ),
                false,
            ),
            $type === EmailConfig::TYPE_CANCELLED_SELF && $isAccountHolder => new WithdrawalLink(
                $this->headlessUrl->orderView($storeId, $orderId, $orderNumber) ?? $baseUrl . '/sales/order/history/',
                true,
            ),
            default => $this->customerViewUrl->resolveLinkForCustomer(
                $orderId,
                $request->getCustomerId(),
                $storeId,
                $baseUrl,
            ),
        };

        // The CTA label follows the destination. Self-cancellation sends account holders to
        // their order history; a guest's link — tokened or not — is not that page, so the
        // account is what decides. The other types land on the request when the link is personal.
        $viewIsPersonal = $type === EmailConfig::TYPE_CANCELLED_SELF ? $isAccountHolder : $viewLink->personal;

        $refundTotal = $dto !== null ? (string) ($dto->refund['total'] ?? '0.00') : '0.00';

        $requestIncrementId = (string) ($request->getIncrementId() ?? sprintf('%09d', (int) $request->getRequestId()));
        $subjectText = match ($type) {
            EmailConfig::TYPE_APPROVED        => (string) __('Your withdrawal request has been approved — Withdrawal #%1', $requestIncrementId),
            EmailConfig::TYPE_DENIED          => (string) __('Update on your withdrawal request — Withdrawal #%1', $requestIncrementId),
            EmailConfig::TYPE_CANCELLED_ADMIN => (string) __('Your withdrawal was cancelled — Withdrawal #%1', $requestIncrementId),
            EmailConfig::TYPE_CANCELLED_SELF  => (string) __('Cancellation confirmed — Withdrawal #%1', $requestIncrementId),
            default                           => '',
        };

        return [
            'subject_text'             => $subjectText,
            'email_header_html'        => $layout->renderHeader(),
            'email_footer_html'        => $layout->renderFooter(),
            'items_html'               => $itemsHtml,
            'consumer_name'            => (string) $request->getCustomerName(),
            'customer_email'           => (string) $request->getCustomerEmail(),
            'request_increment_id'     => (string) ($request->getIncrementId() ?? sprintf('%09d', (int) $request->getRequestId())),
            'order_increment_id'       => $dto !== null ? (string) ($dto->order['increment_id'] ?? '') : '',
            'refund_total'             => $refundTotal,
            'refund_total_formatted'   => $this->emailData->formatPrice($refundTotal, $storeId, $orderCurrency),
            'refund_method'            => $this->emailData->getRefundMethod($orderId),
            'event_date_formatted'     => $this->emailData->formatDate(gmdate('Y-m-d H:i:s'), $storeId),
            'submitted_at_formatted'   => $this->emailData->formatDate((string) $request->getCreatedAt(), $storeId),
            'auto_approved'            => ((string) ($context['admin_id'] ?? '')) === self::ACTOR_SYSTEM_AUTO_APPROVE,
            // StatusMachine renames the `denial_reason` context key to
            // `legal_basis` when building the audit event payload — accept both.
            'denial_reason'            => (string) ($context['denial_reason'] ?? $context['legal_basis'] ?? ''),
            'admin_note'               => (string) ($context['note'] ?? ''),
            'period_days'              => $this->periodDays->getDays($storeId),
            'view_url'                 => $viewLink->url,
            'view_is_personal'         => $viewIsPersonal,
            'support_email'            => $layout->getSupportEmail(),
            'contact_page_url'         => $layout->getContactUrl(),
            'store_name'               => $layout->getStoreName(),
            'store_url'                => $store->getBaseUrl(
                UrlInterface::URL_TYPE_LINK,
                $store->isFrontUrlSecure() ?: null,
            ),
            'items'                    => $dto !== null ? $dto->items : [],
        ];
    }

    /**
     * Resolve store id.
     *
     * @param RequestInterface $request
     * @return int
     */
    private function resolveStoreId(RequestInterface $request): int
    {
        $orderId = (int) $request->getOrderId();
        if ($orderId > 0) {
            try {
                $orderStoreId = (int) $this->orderRepository->get($orderId)->getStoreId();
                if ($orderStoreId > 0) {
                    return $orderStoreId;
                }
            } catch (\Throwable) {
                // fall through
            }
        }
        if ((int) $request->getStoreId() > 0) {
            return (int) $request->getStoreId();
        }
        return (int) ($this->storeManager->getDefaultStoreView()?->getId() ?? 0);
    }
}
