<?php

declare(strict_types=1);

namespace App\Domain\Order;

/**
 * 1 回の注文の合計の金額で受ける範囲（円・設計書 §6-3 G-2）。Stripe の JPY の限度に合わせる。
 * 下は Stripe の最低額（50 円）、上は 1 回の決済の上限（99,999,999 円）。外れたら Stripe を呼ぶ前に断る。
 */
final class ChargeableAmount
{
    public const int MIN = 50;

    public const int MAX = 99_999_999;

    public static function accepts(int $amount): bool
    {
        return $amount >= self::MIN && $amount <= self::MAX;
    }
}
