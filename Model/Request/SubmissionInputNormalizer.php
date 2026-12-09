<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Request;

/**
 * Turns the item selection, per-item reasons and seal answers of a submission into the shapes
 * CreateRequestInput expects. Normalized input passes through unchanged.
 */
class SubmissionInputNormalizer
{
    /**
     * The per-item reason_text column is varchar(500).
     */
    private const REASON_TEXT_MAX_CHARS = 500;

    /**
     * Keeps lines with a numeric order_item_id above zero and a numeric quantity of at least one.
     *
     * @param array<mixed> $raw order_item_id => qty
     * @return array<int, int>
     */
    public function items(array $raw): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            if (!is_numeric($key) || !is_numeric($value)) {
                continue;
            }
            $oid = (int) $key;
            $qty = (int) $value;
            if ($oid > 0 && $qty > 0) {
                $out[$oid] = $qty;
            }
        }
        return $out;
    }

    /**
     * Keeps reasons of selected lines only. The text is cut to 500 characters; a line left with
     * neither code nor text is dropped. RequestCreator checks the code against the order's store
     * and keeps the text only with an "Other" that store enables.
     *
     * @param array<mixed> $raw order_item_id => {code?: string, text?: string}
     * @param array<int, int> $items normalized selection, order_item_id => qty
     * @return array<int, array{code: ?string, text: ?string}>
     */
    public function itemReasons(array $raw, array $items): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            $oid = (int) $key;
            if ($oid <= 0 || !isset($items[$oid]) || !is_array($value)) {
                continue;
            }
            $code = isset($value['code']) && is_string($value['code']) ? trim($value['code']) : '';
            $text = isset($value['text']) && is_string($value['text']) ? trim($value['text']) : '';
            if (mb_strlen($text) > self::REASON_TEXT_MAX_CHARS) {
                $text = mb_substr($text, 0, self::REASON_TEXT_MAX_CHARS);
            }
            if ($code === '' && $text === '') {
                continue;
            }
            $out[$oid] = [
                'code' => $code !== '' ? $code : null,
                'text' => $text !== '' ? $text : null,
            ];
        }
        return $out;
    }

    /**
     * Per-item seal declaration: 1 = opened, 0 = intact; any other value is ignored.
     *
     * @param array<mixed> $raw subject order_item_id => answer
     * @return array<int, bool>
     */
    public function sealAnswers(array $raw): array
    {
        $out = [];
        foreach ($raw as $oid => $value) {
            if (!is_numeric($oid) || !is_scalar($value)) {
                continue;
            }
            if ($value === 1 || $value === '1' || $value === true) {
                $out[(int) $oid] = true;
            } elseif ($value === 0 || $value === '0' || $value === false) {
                $out[(int) $oid] = false;
            }
        }
        return $out;
    }
}
