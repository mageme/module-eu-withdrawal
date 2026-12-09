<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Plugin\Translate;

use MageMe\EUWithdrawal\Model\Locale\LocaleFallbackResolver;
use MageMe\EUWithdrawal\Model\Locale\TranslatePackDictionary;
use Magento\Framework\Translate;

/**
 * Plugin: after `Magento\Framework\Translate::getData()` returns the
 * active locale's translation map, walk the LocaleFallbackResolver chain
 * and merge parent-language CSV strings for any keys still untranslated.
 *
 * Effect: a Magento store at locale "de_AT" transparently sees German
 * (de_DE) strings without us shipping a separate i18n/de_AT.csv. Active-
 * locale strings always win — this plugin only fills gaps.
 *
 * Core asks for the dictionary once per rendered phrase, so the merged map
 * is built once per loaded dictionary and locale and returned as is until
 * either changes. Only the latest merge is kept.
 */
class MergeParentLanguageStrings
{
    /**
     * @var array<string, string>|null The dictionary the memo was merged from.
     */
    private ?array $source = null;

    private string $sourceLocale = '';

    /**
     * @var array<string, string>
     */
    private array $merged = [];

    /**
     * Constructor.
     *
     * @param LocaleFallbackResolver $resolver
     * @param TranslatePackDictionary $dict
     */
    public function __construct(
        private readonly LocaleFallbackResolver $resolver,
        private readonly TranslatePackDictionary $dict,
    ) {
    }

    /**
     * After get data.
     *
     * @param Translate $subject
     * @param array<string, string> $result
     * @return array<string, string>
     */
    public function afterGetData(Translate $subject, array $result): array
    {
        $active = (string) $subject->getLocale();
        if ($active === '' || $active === 'en_US') {
            return $result;
        }

        if ($this->source !== null && $this->sourceLocale === $active && $this->source === $result) {
            $this->source = $result;
            return $this->merged;
        }

        $chain = $this->resolver->resolve($active);
        $merged = $result;

        foreach (array_slice($chain, 1) as $parent) {
            if ($parent === 'en_US') {
                break;
            }
            $parentDict = $this->dict->loadFor($parent);
            if ($parentDict === []) {
                continue;
            }
            foreach ($parentDict as $en => $tr) {
                $existing = $merged[$en] ?? null;
                if ($existing === null || $existing === $en) {
                    $merged[$en] = $tr;
                }
            }
        }

        $this->source = $result;
        $this->sourceLocale = $active;
        $this->merged = $merged;

        return $merged;
    }

    /**
     * Forget the merge once the dictionary is reloaded.
     *
     * @param Translate $subject
     * @param mixed $result
     * @return mixed
     */
    public function afterLoadData(Translate $subject, mixed $result): mixed
    {
        $this->forget();
        return $result;
    }

    /**
     * Forget the merge once the locale changes.
     *
     * @param Translate $subject
     * @param mixed $result
     * @return mixed
     */
    public function afterSetLocale(Translate $subject, mixed $result): mixed
    {
        $this->forget();
        return $result;
    }

    /**
     * Drop the memoised merge.
     *
     * @return void
     */
    private function forget(): void
    {
        $this->source = null;
        $this->sourceLocale = '';
        $this->merged = [];
    }
}
