<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Notification;

use MageMe\EUWithdrawal\Api\RequestRepositoryInterface;
use MageMe\EUWithdrawal\Model\Mail\MailScope;
use Magento\Framework\App\Area;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;

/**
 * Alerts the team that an email could not be sent. The request's store view
 * picks the alert address; the alert is sent with the default-scope email
 * settings.
 */
class DlqAlerter
{
    private const RATE_KEY         = 'eu_withdrawal_dlq_alert_window';
    private const RATE_KEY_WAIVER  = 'eu_withdrawal_waiver_dlq_alert_window';
    private const RATE_TTL         = 900; // 15 minutes
    private const XML_ALERT_ADDRESS = 'mageme_eu_withdrawal/notifications/receipt/alert_address';
    private const XML_GENERAL_EMAIL = 'trans_email/ident_general/email';
    private const TPL_RECEIPT = 'mageme_eu_withdrawal_dlq_alert';
    private const TPL_WAIVER  = 'mageme_eu_withdrawal_waiver_dlq_alert';

    /**
     * Constructor.
     *
     * @param CacheInterface $cache
     * @param TransportBuilder $transportBuilder
     * @param ScopeConfigInterface $scopeConfig
     * @param RequestRepositoryInterface $requestRepository
     * @param OrderRepositoryInterface $orderRepository
     * @param MailScope $mailScope
     */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly TransportBuilder $transportBuilder,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly RequestRepositoryInterface $requestRepository,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly MailScope $mailScope,
    ) {
    }

    /**
     * Alert that a withdrawal receipt could not be sent.
     *
     * @param int $requestId
     * @param int $storeId store view of the request; its alert address applies
     * @return void
     */
    public function alert(int $requestId, int $storeId): void
    {
        $this->send(self::RATE_KEY, self::TPL_RECEIPT, $this->receiptVars($requestId), $storeId);
    }

    /**
     * Alert that a digital waiver confirmation could not be sent.
     *
     * @param string $orderIncrementId
     * @param int $storeId store view of the order; its alert address applies
     * @return void
     */
    public function alertWaiverConfirmation(string $orderIncrementId, int $storeId): void
    {
        $this->send(self::RATE_KEY_WAIVER, self::TPL_WAIVER, ['order_increment_id' => $orderIncrementId], $storeId);
    }

    /**
     * Send one alert per rate window.
     *
     * @param string $rateKey
     * @param string $template
     * @param array<string, mixed> $vars
     * @param int $storeId
     * @return void
     */
    private function send(string $rateKey, string $template, array $vars, int $storeId): void
    {
        $rateKey .= '_' . $storeId;
        if ($this->cache->load($rateKey)) {
            return;
        }
        $address = $this->address($storeId);
        if ($address === '') {
            return;
        }
        $this->transportBuilder
            ->setTemplateIdentifier($template)
            ->setTemplateOptions([
                'area'  => Area::AREA_ADMINHTML,
                'store' => Store::DEFAULT_STORE_ID,
            ])
            ->setTemplateVars($vars)
            ->setFromByScope('general', Store::DEFAULT_STORE_ID)
            ->addTo($address);
        $this->mailScope->sendBuilt(Store::DEFAULT_STORE_ID, $this->transportBuilder->getTransport());
        $this->cache->save('1', $rateKey, [], self::RATE_TTL);
    }

    /**
     * Request and order number of the request whose receipt failed. No admin link: the alert may go to a
     * shared mailbox, and the admin address stays out of email.
     *
     * @param int $requestId
     * @return array<string, string>
     */
    private function receiptVars(int $requestId): array
    {
        $requestNumber = (string) $requestId;
        $orderNumber = '';
        try {
            $request = $this->requestRepository->get($requestId);
            $requestNumber = (string) ($request->getIncrementId() ?: $requestId);
            $orderNumber = (string) $this->orderRepository->get($request->getOrderId())->getIncrementId();
        } catch (\Magento\Framework\Exception\LocalizedException) {
            // the alert still goes out with what is known
        }

        return [
            'request_increment_id' => $requestNumber,
            'order_increment_id'   => $orderNumber,
        ];
    }

    /**
     * Alert recipient for the store view, falling back to its General Contact.
     *
     * @param int $storeId
     * @return string
     */
    private function address(int $storeId): string
    {
        $address = (string) $this->scopeConfig->getValue(self::XML_ALERT_ADDRESS, ScopeInterface::SCOPE_STORE, $storeId);
        if ($address === '') {
            $address = (string) $this->scopeConfig->getValue(self::XML_GENERAL_EMAIL, ScopeInterface::SCOPE_STORE, $storeId);
        }
        return $address;
    }
}
