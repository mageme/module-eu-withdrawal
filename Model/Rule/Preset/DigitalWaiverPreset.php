<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Rule\Preset;

use MageMe\EUWithdrawal\Api\Data\EligibilityDecisionInterface;
use MageMe\EUWithdrawal\Api\Data\EligibilityRequestInterface;
use MageMe\EUWithdrawal\Model\Waiver\WaiverConsentCheck;
use MageMe\EUWithdrawal\Model\Waiver\WaiverEventReader;
use MageMe\EUWithdrawal\Service\DigitalContentDetector;
use Magento\Framework\App\Config\ScopeConfigInterface;

class DigitalWaiverPreset extends AbstractPreset
{
    public const CODE = 'preset_digital_waiver';
    public const CONFIG_PATH = 'mageme_eu_withdrawal/eligibility/digital/enabled';

    /**
     * Constructor.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param WaiverEventReader $reader
     * @param WaiverConsentCheck $consentCheck
     * @param DigitalContentDetector $detector
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        private readonly WaiverEventReader $reader,
        private readonly WaiverConsentCheck $consentCheck,
        private readonly DigitalContentDetector $detector,
    ) {
        parent::__construct($scopeConfig);
    }

    /**
     * Get code.
     *
     * @return string
     */
    public function getCode(): string
    {
        return self::CODE;
    }

    /**
     * Get config path.
     *
     * @return string
     */
    protected function getConfigPath(): string
    {
        return self::CONFIG_PATH;
    }

    /**
     * Do evaluate.
     *
     * @param EligibilityRequestInterface $request
     * @param EligibilityDecisionInterface $current
     * @return EligibilityDecisionInterface
     */
    protected function doEvaluate(
        EligibilityRequestInterface $request,
        EligibilityDecisionInterface $current,
    ): EligibilityDecisionInterface {
        $decision = $current->withApplied(self::CODE);

        $product = $request->getCurrentProduct();
        $item = $request->getCurrentItem();
        if ($product === null || $item === null) {
            return $decision;
        }
        if (!$this->detector->isDigitalItem($item)) {
            return $decision;
        }

        $order = $request->getOrder();
        $orderId = (int) $order->getEntityId();
        $orderItemId = (int) $item->getItemId();
        if ($orderId === 0 || $orderItemId === 0) {
            return $decision;
        }
        // Consent and confirmation are recorded on the line the customer saw at
        // checkout; a bundle item withdrawn on its own carries them on its bundle.
        $consentLineId = (int) $item->getParentItemId() ?: $orderItemId;
        $performanceLineIds = $this->performanceLineIds($item, $product);
        if ($performanceLineIds === []) {
            return $decision;
        }

        if (!$this->reader->hasBothConsents($orderId, $consentLineId)) {
            return $decision;
        }
        $confirmedAt = $this->reader->confirmationSentAt($orderId, $consentLineId);
        if ($confirmedAt === null) {
            return $decision;
        }
        // Art. 16(m) needs the confirmation before performance begins: a start
        // recorded before the confirmation email does not count.
        foreach ($performanceLineIds as $lineId) {
            $startedAt = $this->reader->performanceStartedAt($orderId, $lineId);
            if ($startedAt === null || strcmp($startedAt, $confirmedAt) < 0) {
                return $decision;
            }
        }

        // The waiver counts whatever wording it was given to.
        $events = WaiverEventReader::sinceLastRevoke($this->reader->findEventsForOrder($orderId)[$consentLineId] ?? []);
        if ($this->consentCheck->countingSet($events) === []) {
            return $decision;
        }

        return $decision->withDeny('art_16_m_digital_waiver', 'Art. 16(m)');
    }

    /**
     * Order lines whose start of performance decides the exclusion.
     *
     * A configurable or bundle product that carries the digital and the
     * integration flags itself is performed on its own line. Otherwise a
     * configurable line is performed through its downloadable variant, and a
     * whole bundle is excluded only when every item in it is digital content
     * with a recordable start, and each of them has started; a bundle with a
     * physical part keeps the right of withdrawal.
     *
     * @param \Magento\Sales\Api\Data\OrderItemInterface $item
     * @param \Magento\Catalog\Api\Data\ProductInterface $product the product of $item
     * @return int[]
     */
    private function performanceLineIds($item, $product): array
    {
        $type = (string) $product->getTypeId();
        // A composite product flagged on its own is reported on its own line.
        if (($type !== 'configurable' && $type !== 'bundle')
            || ($this->detector->isDigitalProduct($product) && $this->detector->isPerformanceReported($product))
        ) {
            return [(int) $item->getItemId()];
        }
        $ids = [];
        foreach ($item->getChildrenItems() ?: [] as $child) {
            $childProduct = $child->getProduct();
            $counts = $childProduct !== null
                && $this->detector->isDigitalProduct($childProduct)
                && $this->detector->canRecordPerformance($childProduct);
            if ($type === 'bundle' && !$counts) {
                return [];
            }
            if ($counts) {
                $ids[] = (int) $child->getItemId();
            }
        }
        return $ids;
    }
}
