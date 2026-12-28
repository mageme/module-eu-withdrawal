<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Waiver;

use MageMe\EUWithdrawal\Block\Email\LayoutFactory;
use MageMe\EUWithdrawal\Model\Frontend\HeadlessUrlBuilder;
use MageMe\EUWithdrawal\Model\Mail\EmailConfig;
use MageMe\EUWithdrawal\Model\Mail\EmailDataResolver;
use Magento\Framework\App\Area;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Builds the durable-medium waiver-confirmation email (Art. 11a(4) CRD).
 * Wraps the legal-text snapshot in the shared `Block\Email\Layout` so the
 * email matches the rest of the customer-facing family (header, USP strip,
 * social footer). Template ID and BCC are merchant-configurable via
 * `notifications/waiver_confirmation` admin section.
 */
class WaiverEmailRenderer
{
    public const TPL_MERCHANT = 'mageme_eu_withdrawal_waiver_confirmation_merchant_bcc';

    /**
     * Constructor.
     *
     * @param TransportBuilder $transportBuilder
     * @param LayoutFactory $layoutFactory
     * @param EmailConfig $emailConfig
     * @param EmailDataResolver $emailData
     * @param StoreManagerInterface $storeManager
     * @param UrlInterface $urlBuilder
     * @param HeadlessUrlBuilder $headlessUrl
     */
    public function __construct(
        private readonly TransportBuilder $transportBuilder,
        private readonly LayoutFactory $layoutFactory,
        private readonly EmailConfig $emailConfig,
        private readonly EmailDataResolver $emailData,
        private readonly StoreManagerInterface $storeManager,
        private readonly UrlInterface $urlBuilder,
        private readonly HeadlessUrlBuilder $headlessUrl,
    ) {
    }

    /**
     * Render consumer.
     *
     * @param WaiverConfirmationDto $dto
     * @param int $storeId
     * @return TransportInterface
     */
    public function renderConsumer(WaiverConfirmationDto $dto, int $storeId): TransportInterface
    {
        $template = $this->emailConfig->getTemplate(EmailConfig::TYPE_WAIVER_CONFIRMATION, $storeId);
        if ($template === '') {
            $template = 'mageme_eu_withdrawal_digital_waiver_email_template';
        }
        $vars = $this->buildVars($dto, $storeId);
        return $this->build($template, $storeId, $dto->customerEmail, $vars);
    }

    /**
     * Render the merchant copy, addressed to every address in BCC Merchant.
     *
     * @param WaiverConfirmationDto $dto
     * @param int $storeId
     * @return TransportInterface
     */
    public function renderMerchantBcc(WaiverConfirmationDto $dto, int $storeId): TransportInterface
    {
        $vars = $this->buildVars($dto, $storeId);
        // The merchant copy is an audit record — its timestamps keep the seconds
        // the customer-facing format drops.
        $vars['waiver']['consent_at_formatted'] = $this->formatUtcExact($dto->consentAt);
        $vars['waiver']['ack_at_formatted'] = $this->formatUtcExact($dto->ackAt);
        $recipients = $this->emailConfig->getBccList(EmailConfig::TYPE_WAIVER_CONFIRMATION, $storeId);
        return $this->build(self::TPL_MERCHANT, $storeId, $recipients, $vars);
    }

    /**
     * Second-precise UTC stamp for the merchant archive copy.
     *
     * @param string $mysqlDate
     * @return string
     */
    private function formatUtcExact(string $mysqlDate): string
    {
        if ($mysqlDate === '') {
            return '';
        }
        try {
            $dt = new \DateTimeImmutable($mysqlDate, new \DateTimeZone('UTC'));
            return $dt->format('M j, Y H:i:s') . ' UTC';
        } catch (\Throwable) {
            return $mysqlDate;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildVars(WaiverConfirmationDto $dto, int $storeId): array
    {
        $layout = $this->layoutFactory->create();
        $layout->setData('store_id', $storeId);
        $layout->setData(
            'disclaimer',
            (string) __('This is your durable-medium copy of the waiver you signed at checkout (Art. 11a(4) Directive 2011/83/EU).'),
        );

        $store = $this->storeManager->getStore($storeId);
        $orderUrl = $this->headlessUrl->orderView($storeId, $dto->orderId, $dto->orderIncrementId)
            ?? rtrim($store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $store->isFrontUrlSecure() ?: null), '/')
                . '/sales/order/view/order_id/' . $dto->orderId . '/';

        $waiver = $dto->toArray();
        $waiver['items_html'] = $this->buildItemsHtml($dto, $storeId);
        $waiver['consent_at_formatted'] = $this->emailData->formatDateTime($dto->consentAt, $storeId);
        $waiver['ack_at_formatted'] = $this->emailData->formatDateTime($dto->ackAt, $storeId);
        // Reference shows e.g. "WV-7-1730131989" — order id + epoch from consent_at
        $waiver['ip'] = $waiver['ip'] ?? '—';
        $waiver['text_hash_short'] = $this->shortHash($dto);
        $waiver['text_hash_full'] = $this->fullHash($dto);

        return [
            'subject_text'     => (string) __('Digital content waiver confirmation — Order %1', (string) ($waiver[WaiverConfirmationDto::ORDER_INCREMENT_ID] ?? '')),
            'waiver'           => $waiver,
            'view_url'         => $orderUrl,
            // The order page needs an account; a guest gets no button rather than a login wall.
            'view_is_personal' => $dto->customerId > 0,
            'email_header_html' => $layout->renderHeader(),
            'email_footer_html' => $layout->renderFooter(),
        ];
    }

    /**
     * Build items html.
     *
     * @param WaiverConfirmationDto $dto
     * @param int $storeId
     * @return string
     */
    private function buildItemsHtml(WaiverConfirmationDto $dto, int $storeId): string
    {
        $rows = '';
        foreach ($dto->items as $item) {
            $name = htmlspecialchars((string) $item->name, ENT_QUOTES, 'UTF-8');
            $sku = htmlspecialchars((string) $item->sku, ENT_QUOTES, 'UTF-8');
            $rows .= '<tr><td style="padding:10px 12px;border-bottom:1px solid #f1f3f5;font-family:Helvetica,Arial,sans-serif;font-size:13px;color:#1a1a1a;">'
                . '<div style="font-weight:600;">' . $name . '</div>'
                . '<div style="font-size:11px;color:#6b7280;">' . $sku . '</div>'
                . '</td>'
                . '<td align="right" style="padding:10px 12px;border-bottom:1px solid #f1f3f5;font-family:Helvetica,Arial,sans-serif;font-size:13px;color:#374151;">'
                . '<span style="display:inline-block;background:#dcfce7;color:#15803d;border-radius:12px;padding:2px 8px;font-size:11px;font-weight:600;">'
                . htmlspecialchars((string) __('Waived'), ENT_QUOTES, 'UTF-8')
                . '</span>'
                . '</td></tr>';
        }
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" '
            . 'style="border:1px solid #e5e7eb;border-radius:4px;border-collapse:separate;">' . $rows . '</table>';
    }

    /**
     * Short hash.
     *
     * @param WaiverConfirmationDto $dto
     * @return string
     */
    private function shortHash(WaiverConfirmationDto $dto): string
    {
        // Display-only badge: abbreviated SHA-256 of the accepted legal-text
        // snapshots. Not the stored waiver_text_hash, which also covers
        // locale + jurisdiction (WaiverTextHasher) — never compare the two.
        $hash = $this->fullHash($dto);
        return substr($hash, 0, 8) . '…' . substr($hash, -5);
    }

    /**
     * Complete SHA-256 of the accepted legal-text snapshots, usable for
     * verification against a kept copy of this email.
     *
     * @param WaiverConfirmationDto $dto
     * @return string
     */
    private function fullHash(WaiverConfirmationDto $dto): string
    {
        return hash('sha256', $dto->consentSnapshot . "\n\n---\n\n" . $dto->ackSnapshot);
    }

    /**
     * @param string|string[] $to
     * @param array<string, mixed> $vars
     */
    private function build(string $template, int $storeId, string|array $to, array $vars): TransportInterface
    {
        try {
            $this->transportBuilder
                ->setTemplateIdentifier($template)
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars($vars)
                ->setFromByScope($this->emailConfig->getIdentity(EmailConfig::TYPE_WAIVER_CONFIRMATION, $storeId), $storeId)
                ->addTo($to);
            return $this->transportBuilder->getTransport();
        } catch (\Throwable $t) {
            throw new LocalizedException(__('Waiver email render failed: %1', $t->getMessage()), $t);
        }
    }
}
