<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Controller\Withdraw\Waiver;

use MageMe\EUWithdrawal\Model\ModuleConfig;
use MageMe\EUWithdrawal\Model\Scope\WithdrawalScope;
use MageMe\EUWithdrawal\Model\Waiver\WaiverConsentCheck;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventReader;
use MageMe\EUWithdrawal\Plugin\Sales\OrderPlacementGuard;
use MageMe\EUWithdrawal\Service\DigitalContentDetector;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Store\Model\ScopeInterface;

class Context implements HttpGetActionInterface
{
    /**
     * Constructor.
     *
     * @param CheckoutSession $checkoutSession
     * @param DigitalContentDetector $detector
     * @param WaiverEventReader $reader
     * @param WaiverConsentCheck $consentCheck
     * @param JsonFactory $jsonFactory
     * @param WithdrawalScope $withdrawalScope
     * @param ModuleConfig $moduleConfig
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly DigitalContentDetector $detector,
        private readonly WaiverEventReader $reader,
        private readonly WaiverConsentCheck $consentCheck,
        private readonly JsonFactory $jsonFactory,
        private readonly WithdrawalScope $withdrawalScope,
        private readonly ModuleConfig $moduleConfig,
        private readonly ScopeConfigInterface $scopeConfig,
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
        $stepOn = $this->moduleConfig->isEnabled()
            && $this->scopeConfig->isSetFlag(OrderPlacementGuard::XML_DIGITAL_ENABLED, ScopeInterface::SCOPE_STORE);
        if (!$stepOn || !$this->withdrawalScope->quoteInScope($quote)) {
            return $this->jsonFactory->create()->setData([
                'items' => [],
                'locale' => null,
                'jurisdiction' => null,
            ]);
        }
        $digital = $this->detector->filterDigitalItems($quote->getAllVisibleItems());
        $texts = $this->consentCheck->textsForCart($quote);

        $items = [];
        $accepted = true;
        foreach ($digital as $qi) {
            $items[] = [
                'quote_item_id' => (int) $qi->getItemId(),
                'sku' => (string) $qi->getSku(),
                'name' => (string) $qi->getName(),
                'qty' => (float) $qi->getQty(),
                'consent_text' => $texts['consent'],
                'acknowledgment_text' => $texts['acknowledgment'],
                'waiver_text_hash' => $texts['hash'],
                'locale' => $texts['locale'],
                'jurisdiction' => $texts['jurisdiction'],
            ];
            $accepted = $accepted
                && $this->consentCheck->countingSet($this->reader->findQuoteEvents((int) $qi->getItemId())) !== [];
        }
        return $this->jsonFactory->create()->setData([
            'items' => $items,
            'locale' => $texts['locale'],
            'jurisdiction' => $texts['jurisdiction'],
            'accepted' => $accepted,
        ]);
    }
}
