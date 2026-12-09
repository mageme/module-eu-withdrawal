<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Waiver;

use MageMe\EUWithdrawal\Service\DigitalContentDetector;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The waiver words a cart's shopper is shown, and whether a cart line holds the waiver.
 *
 * A line holds the waiver when it has the affirmation, the express consent and the acknowledgment, each given since
 * its last revoke, whatever wording, language or country each was given to.
 */
class WaiverConsentCheck
{
    private const GENERIC = '__eu_generic__';
    private const SNAPSHOT_SEPARATOR = "\n\n---\n\n";
    private const SET = [WaiverEventReader::EVT_AFFIRM, WaiverEventReader::EVT_CONSENT, WaiverEventReader::EVT_LOSS];

    /**
     * Constructor.
     *
     * @param WaiverTextResolver $resolver
     * @param WaiverTextHasher $hasher
     * @param StoreManagerInterface $storeManager
     * @param ScopeConfigInterface $scopeConfig
     * @param WaiverEventReader $reader
     * @param DigitalContentDetector $detector
     */
    public function __construct(
        private readonly WaiverTextResolver $resolver,
        private readonly WaiverTextHasher $hasher,
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly WaiverEventReader $reader,
        private readonly DigitalContentDetector $detector,
    ) {
    }

    /**
     * The waiver texts the cart's shopper is to be shown.
     *
     * While every digital line of the cart holds an affirmation of one wording, that wording with the locale, country
     * and hash it was recorded with. Otherwise the texts of the billing country, or of the store's default country
     * while the billing country is not known.
     *
     * @param CartInterface $quote
     * @return array{locale: string, jurisdiction: ?string, consent: string, acknowledgment: string, snapshot: string, hash: string}
     */
    public function textsForCart(CartInterface $quote): array
    {
        $agreed = $this->agreedTexts($quote);
        if ($agreed !== null) {
            return $agreed;
        }
        $storeId = (int) $quote->getStoreId();
        return $this->texts($storeId, $this->country($quote->getBillingAddress()?->getCountryId(), $storeId));
    }

    /**
     * Whether the record is an affirmation, consent or acknowledgment given; the caller passes records recorded
     * since the line's last revoke.
     *
     * @param array<string, mixed> $event
     * @return bool
     */
    public function counts(array $event): bool
    {
        return in_array((string) ($event['event_type'] ?? ''), self::SET, true)
            && (int) ($event['consent_value'] ?? 0) === 1;
    }

    /**
     * The affirmation, consent and acknowledgment records of a line, when it holds all three.
     *
     * @param list<array<string, mixed>> $events the line's records since its last revoke
     * @return int[] their event ids, empty when one of the three is missing
     */
    public function countingSet(array $events): array
    {
        $ids = [];
        $types = [];
        foreach ($events as $event) {
            if ($this->counts($event)) {
                $ids[] = (int) ($event['event_id'] ?? 0);
                $types[(string) $event['event_type']] = true;
            }
        }
        return count($types) === count(self::SET) ? $ids : [];
    }

    /**
     * Whether the cart line holds the waiver: its affirmation, consent and acknowledgment since its last revoke.
     *
     * @param int $quoteItemId
     * @return bool
     */
    public function holds(int $quoteItemId): bool
    {
        return $this->countingSet($this->reader->findQuoteEvents($quoteItemId)) !== [];
    }

    /**
     * The wording of the affirmations held by every digital line of the cart, when they are all of one wording.
     *
     * @param CartInterface $quote
     * @return array{locale: string, jurisdiction: ?string, consent: string, acknowledgment: string, snapshot: string, hash: string}|null
     */
    private function agreedTexts(CartInterface $quote): ?array
    {
        $digital = $this->detector->filterDigitalItems($quote->getAllVisibleItems());
        $agreed = null;
        foreach ($digital as $item) {
            $held = false;
            foreach ($this->reader->findQuoteEvents((int) $item->getItemId()) as $event) {
                if (($event['event_type'] ?? '') !== WaiverEventReader::EVT_AFFIRM || !$this->counts($event)) {
                    continue;
                }
                $wording = [
                    'locale' => (string) ($event['locale'] ?? ''),
                    'jurisdiction' => (string) ($event['jurisdiction'] ?? ''),
                    'snapshot' => (string) ($event['waiver_text_snapshot'] ?? ''),
                    'hash' => (string) ($event['waiver_text_hash'] ?? ''),
                ];
                if ($agreed !== null && $agreed !== $wording) {
                    return null;
                }
                $agreed = $wording;
                $held = true;
            }
            if (!$held) {
                return null;
            }
        }
        if ($agreed === null || $agreed['locale'] === '' || $agreed['hash'] === '') {
            return null;
        }
        $texts = explode(self::SNAPSHOT_SEPARATOR, $agreed['snapshot']);
        if (count($texts) !== 2 || $texts[0] === '' || $texts[1] === '') {
            return null;
        }
        return [
            'locale' => $agreed['locale'],
            'jurisdiction' => preg_match('/^[A-Z]{2}$/', $agreed['jurisdiction']) ? $agreed['jurisdiction'] : null,
            'consent' => $texts[0],
            'acknowledgment' => $texts[1],
            'snapshot' => $agreed['snapshot'],
            'hash' => $agreed['hash'],
        ];
    }

    /**
     * The billing country, upper case, or the store's default country when it is not known.
     *
     * @param mixed $billingCountry
     * @param int $storeId
     * @return string empty when neither is set
     */
    private function country(mixed $billingCountry, int $storeId): string
    {
        $country = strtoupper(substr((string) $billingCountry, 0, 2));
        if ($country !== '') {
            return $country;
        }
        $default = $this->scopeConfig->getValue(
            DirectoryHelper::XML_PATH_DEFAULT_COUNTRY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return strtoupper(substr((string) $default, 0, 2));
    }

    /**
     * Texts, snapshot and hash for the store locale and the country.
     *
     * @param int $storeId
     * @param string $country
     * @return array{locale: string, jurisdiction: ?string, consent: string, acknowledgment: string, snapshot: string, hash: string}
     */
    private function texts(int $storeId, string $country): array
    {
        $locale = (string) $this->storeManager->getStore($storeId)->getConfig('general/locale/code');
        $key = $country !== '' ? $country : self::GENERIC;
        $texts = $this->resolver->resolve($locale, $key, $storeId);
        return [
            'locale' => $locale,
            'jurisdiction' => $country !== '' ? $country : null,
            'consent' => $texts['consent'],
            'acknowledgment' => $texts['acknowledgment'],
            'snapshot' => $texts['consent'] . self::SNAPSHOT_SEPARATOR . $texts['acknowledgment'],
            'hash' => $this->hasher->hash($texts['consent'], $texts['acknowledgment'], $locale, $key),
        ];
    }
}
