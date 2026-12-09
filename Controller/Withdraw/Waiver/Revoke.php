<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Controller\Withdraw\Waiver;

use MageMe\EUWithdrawal\Model\Security\ClientIp;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventWriter;
use MageMe\EUWithdrawal\Model\Waiver\WaiverConsentCheck;
use MageMe\EUWithdrawal\Service\DigitalContentDetector;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * The customer unticked a waiver checkbox at checkout: the waiver of every digital line of the session cart is
 * revoked. Lines that hold no consent are left alone, and the answer is the same either way.
 */
class Revoke implements HttpPostActionInterface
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
        $quote = $this->checkoutSession->getQuote();
        $digital = $this->detector->filterDigitalItems($quote->getAllVisibleItems());
        if ($digital !== []) {
            $texts = $this->consentCheck->textsForCart($quote);
            $base = [
                'order_id' => 0,
                'waiver_text_snapshot' => $texts['snapshot'],
                'waiver_text_hash' => $texts['hash'],
                'locale' => $texts['locale'],
                'jurisdiction' => $texts['jurisdiction'],
                'ip' => $this->clientIp->get(),
                'user_agent' => (string) $this->request->getServerValue('HTTP_USER_AGENT', ''),
            ];
            $lineIds = array_map(static fn ($quoteItem): int => (int) $quoteItem->getItemId(), $digital);
            $this->writer->withCartLinesLock($lineIds, function () use ($digital, $base): void {
                foreach ($digital as $quoteItem) {
                    $this->writer->revoke($base + [
                        'quote_item_id' => (int) $quoteItem->getItemId(),
                        'product_sku' => (string) $quoteItem->getSku(),
                    ]);
                }
            });
        }
        return $this->jsonFactory->create()->setData(['ok' => true]);
    }
}
