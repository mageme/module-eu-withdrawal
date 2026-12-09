<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Plugin\Sales;

use MageMe\EUWithdrawal\Exception\OrderWaiverIncompleteException;
use MageMe\EUWithdrawal\Model\Scope\WithdrawalScope;
use MageMe\EUWithdrawal\Model\ModuleConfig;
use MageMe\EUWithdrawal\Model\Waiver\WaiverConsentCheck;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventReader;
use MageMe\EUWithdrawal\Service\DigitalContentDetector;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\State;
use Magento\Quote\Api\CartManagementInterface as Subject;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Store\Model\ScopeInterface;

class OrderPlacementGuard
{
    public const XML_DIGITAL_ENABLED = 'mageme_eu_withdrawal/digital_waiver/enabled';
    public const XML_ENFORCE_ON_API  = 'mageme_eu_withdrawal/digital_waiver/enforce_on_api';

    private const HEADLESS_AREAS = ['webapi_rest', 'graphql'];

    /**
     * Constructor.
     *
     * @param WaiverEventReader $reader
     * @param WaiverConsentCheck $consentCheck
     * @param DigitalContentDetector $detector
     * @param CartRepositoryInterface $cartRepo
     * @param ModuleConfig $moduleConfig
     * @param ScopeConfigInterface $scopeConfig
     * @param State $appState
     * @param WithdrawalScope $withdrawalScope
     */
    public function __construct(
        private readonly WaiverEventReader $reader,
        private readonly WaiverConsentCheck $consentCheck,
        private readonly DigitalContentDetector $detector,
        private readonly CartRepositoryInterface $cartRepo,
        private readonly ModuleConfig $moduleConfig,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly State $appState,
        private readonly WithdrawalScope $withdrawalScope,
    ) {
    }

    /**
     * Before place order.
     *
     * @param Subject $subject
     * @param int $cartId
     * @param mixed $paymentMethod
     * @return array
     */
    public function beforePlaceOrder(Subject $subject, int $cartId, $paymentMethod = null): array
    {
        $quote = $this->cartRepo->get($cartId);
        $storeId = (int) $quote->getStoreId();

        if (!$this->moduleConfig->isEnabled($storeId)
            || !$this->scopeConfig->isSetFlag(self::XML_DIGITAL_ENABLED, ScopeInterface::SCOPE_STORE, $storeId)
        ) {
            return [$cartId, $paymentMethod];
        }
        if ($this->isHeadless()
            && !$this->scopeConfig->isSetFlag(self::XML_ENFORCE_ON_API, ScopeInterface::SCOPE_STORE, $storeId)
        ) {
            return [$cartId, $paymentMethod];
        }
        if (!$this->withdrawalScope->quoteInScope($quote)) {
            return [$cartId, $paymentMethod];
        }

        $digital = $this->detector->filterDigitalItems($quote->getAllVisibleItems());
        if (empty($digital)) {
            return [$cartId, $paymentMethod];
        }
        foreach ($digital as $qi) {
            if ($this->consentCheck->countingSet($this->reader->findQuoteEvents((int) $qi->getItemId())) !== []) {
                continue;
            }
            throw new OrderWaiverIncompleteException(__('Digital content waiver is incomplete for item %1.', (string) $qi->getSku()));
        }
        return [$cartId, $paymentMethod];
    }

    /**
     * Whether the current request is a headless (REST/GraphQL) entry point.
     *
     * @return bool
     */
    private function isHeadless(): bool
    {
        try {
            return in_array($this->appState->getAreaCode(), self::HEADLESS_AREAS, true);
        } catch (\Throwable) {
            return false;
        }
    }
}
