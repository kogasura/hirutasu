<?php

declare(strict_types=1);

namespace App\Domain\Order;

use InvalidArgumentException;

/**
 * 売値を決める 1 か所（設計書 §6-5）。売値＝店の価格＋現場の加算額（円・整数・税込み）。
 * 加算額は売値の一部で、品目の税の率に従う（分けて見せない・D-28）。
 */
final class SalePrice
{
    /** sites.markup の CHECK（BETWEEN 0 AND 10000）と同じ上限 */
    private const int MAX_MARKUP = 10000;

    public static function of(int $unitPrice, int $markup): int
    {
        if ($unitPrice < 0) {
            throw new InvalidArgumentException('店の価格は 0 以上です。');
        }

        if ($markup < 0 || $markup > self::MAX_MARKUP) {
            throw new InvalidArgumentException('加算額は 0 から '.self::MAX_MARKUP.' です。');
        }

        return $unitPrice + $markup;
    }
}
