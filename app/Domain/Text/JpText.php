<?php

declare(strict_types=1);

namespace App\Domain\Text;

/**
 * 字の前後の空白を落とす決まりの 1 か所。
 * 判定（KitchenReadiness など）も保存の側（後の FormRequest）も、この JpText::trim を使う。
 * 落とす字: \s・\p{Z}（全角の空白・NBSP を含む）・\p{Cf}（ゼロ幅の字）・\p{Cc}（制御文字）。
 */
final class JpText
{
    private const string EDGE = '[\s\p{Z}\p{Cf}\p{Cc}]+';

    /**
     * 前後の空白を落とす。正しくない UTF-8 は空として返す。
     */
    public static function trim(string $value): string
    {
        return preg_replace('/\A'.self::EDGE.'|'.self::EDGE.'\z/u', '', $value) ?? '';
    }

    /**
     * 前後を落として何も残らなければ空と見る。
     */
    public static function isBlank(string $value): bool
    {
        return self::trim($value) === '';
    }
}
