<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Frontend\FormContext;

/**
 * Wording of the per-line seal question: the question itself and the
 * consequence of answering that the seal is broken.
 */
class SealQuestionTexts
{
    /**
     * Static utility; not instantiable.
     */
    private function __construct()
    {
    }

    /**
     * Question and hint for a seal kind ('hygiene' or 'av').
     *
     * @param string $kind
     * @return array{question: string, hint: string}
     * @throws \InvalidArgumentException When the kind carries no seal question.
     */
    public static function forKind(string $kind): array
    {
        return match ($kind) {
            'hygiene' => [
                'question' => (string) __('Is the hygiene seal still intact?'),
                'hint' => (string) __('Once unsealed, this item is excluded from the right of withdrawal (Art. 16(e) Directive 2011/83/EU).'),
            ],
            'av' => [
                'question' => (string) __('Is the original software / media seal still intact?'),
                'hint' => (string) __('Once unsealed, this item is excluded from the right of withdrawal (Art. 16(i) Directive 2011/83/EU).'),
            ],
            default => throw new \InvalidArgumentException(sprintf('No seal question for kind "%s".', $kind)),
        };
    }
}
