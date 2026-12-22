<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Text\JpText;
use Normalizer;

/**
 * 新しい端末の確認コード（6 桁の数字・D-105）を作る・入力をそろえる・比べる。純粋な関数だけ。
 */
final class LoginCode
{
    /** そろえた後の形（6 桁の半角の数字） */
    public const string PATTERN = '/\A\d{6}\z/';

    /** 間に入っていても外す字（空白・ハイフン・ダッシュ・マイナス・長音の記号） */
    private const string SEPARATORS = '/[\s\p{Z}\x{2010}-\x{2015}\x{2212}\x{30FC}\-]+/u';

    /**
     * 000000〜999999 の 6 桁（random_int で作る）。
     */
    public static function generate(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * 入力をそろえる。前後の空白を落とし、NFKC で全角の数字を半角にし、間の空白とハイフンを外す。
     * スマホの日本語の入力で全角になったり、「123 456」「123-456」と打たれたりするため。
     * 形（6 桁か）は見ない。呼ぶ側が PATTERN で見る。
     */
    public static function normalize(string $input): string
    {
        $normalized = Normalizer::normalize(JpText::trim($input), Normalizer::FORM_KC);

        if (! is_string($normalized)) {
            return '';
        }

        return preg_replace(self::SEPARATORS, '', $normalized) ?? '';
    }

    /**
     * 送ったコードと、そろえた入力が同じか（比べる時間を中身で変えない）。
     */
    public static function matches(#[\SensitiveParameter] string $expected, #[\SensitiveParameter] string $input): bool
    {
        return preg_match(self::PATTERN, $input) === 1 && hash_equals($expected, $input);
    }
}
