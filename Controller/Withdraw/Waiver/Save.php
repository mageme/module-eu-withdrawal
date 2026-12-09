<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Controller\Withdraw\Waiver;

use MageMe\EUWithdrawal\Model\Security\ClientIp;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventReader;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventWriter;
use MageMe\EUWithdrawal\Model\Waiver\WaiverConsentCheck;
use MageMe\EUWithdrawal\Service\DigitalContentDetector;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Controller\Result\JsonFactory;

class Save implements HttpPostActionInterface
{
    /**
     * Constructor.
     *
     * @param CheckoutSession $checkoutSession
     * @param WaiverEventWriter $writer
     * @param WaiverConsentCheck $consentCheck
     * @param HttpRequest $request
     * @param JsonFactory $jsonFactory
     * @param ClientIp $clientIp
     * @param DigitalContentDetector $detector
     */
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly WaiverEventWriter $writer,
        private readonly WaiverConsentCheck $consentCheck,
        private readonly HttpRequest $request,
        private readonly JsonFactory $jsonFactory,
        private readonly ClientIp $clientIp,
        private readonly DigitalContentDetector $detector,
    ) {
    }

    /**
     * Execute.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $json = $this->jsonFactory->create();
        $body = json_decode((string) $this->request->getContent(), true) ?: [];
        $consent = !empty($body['consent_express']);
        $lossAck = !empty($body['loss_ack']);
        if (!$consent || !$lossAck) {
            return $json->setHttpResponseCode(400)->setData(['error' => 'both_checkboxes_required']);
        }

        $quote = $this->checkoutSession->getQuote();
        $ownItemIds = [];
        foreach ($this->detector->filterDigitalItems($quote->getAllVisibleItems()) as $quoteItem) {
            $ownItemIds[(int) $quoteItem->getItemId()] = true;
        }
        $texts = $this->consentCheck->textsForCart($quote);
        $expectedHash = $texts['hash'];

        $bases = [];
        foreach ((array) ($body['items'] ?? []) as $item) {
            $providedHash = (string) ($item['waiver_text_hash'] ?? '');
            if (!hash_equals($expectedHash, $providedHash)) {
                // The hash is jurisdiction-bound; a concurrent address commit can
                // outdate the client copy. Signal a retryable conflict, not a 500.
                return $json->setHttpResponseCode(409)->setData([
                    'error' => 'hash_mismatch',
                    'quote_item_id' => (int) ($item['quote_item_id'] ?? 0),
                ]);
            }
            $quoteItemId = (int) ($item['quote_item_id'] ?? 0);
            if ($quoteItemId <= 0) {
                continue;
            }
            if (!isset($ownItemIds[$quoteItemId])) {
                continue;
            }

            $bases[$quoteItemId] = [
                'order_id' => 0,
                'quote_item_id' => $quoteItemId,
                'consent_value' => 1,
                'waiver_text_snapshot' => $texts['snapshot'],
                'waiver_text_hash' => $expectedHash,
                'locale' => $texts['locale'],
                'jurisdiction' => $texts['jurisdiction'],
                'ip' => $this->clientIp->get(),
                'user_agent' => (string) $this->request->getServerValue('HTTP_USER_AGENT', ''),
            ];
        }
        if ($bases !== []) {
            $this->writer->withCartLinesLock(array_keys($bases), function () use ($bases): void {
                $open = array_filter(array_keys($bases), fn (int $id): bool => !$this->consentCheck->holds($id));
                if ($open === []) {
                    return;
                }
                foreach ($bases as $base) {
                    $this->writer->revokeOtherWording($base);
                    $this->writer->upsert($base + ['event_type' => WaiverEventReader::EVT_AFFIRM]);
                    $this->writer->write($base + ['event_type' => WaiverEventReader::EVT_CONSENT]);
                    $this->writer->write($base + ['event_type' => WaiverEventReader::EVT_LOSS]);
                }
            });
        }
        return $json->setData(['ok' => true]);
    }
}
