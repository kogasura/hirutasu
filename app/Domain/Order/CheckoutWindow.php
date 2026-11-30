<?php

declare(strict_types=1);

namespace App\Domain\Order;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * 決済画面の期限（設計書 §6-5・D-40）。値はこの 2 つだけ。
 *
 * - 注文の期限（hold_expires_at）: 作成の tx1 で 1 回だけ「今＋10 分」と決める。
 * - Stripe の expires_at: 注文の期限＋21 分（＝注文から 31 分）。Stripe は 30 分未満を指定できないので、
 *   最短 30 分に余裕 1 分。tx1 の同じ時刻から作り、再試行でも変えない。
 */
final class CheckoutWindow
{
    private const int HOLD_MINUTES = 10;

    private const int STRIPE_EXTRA_MINUTES = 21;

    /**
     * 注文の期限。渡した時刻のタイムゾーンのまま返す。
     */
    public static function holdExpiresAt(DateTimeInterface $now): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($now)->add(new DateInterval('PT'.self::HOLD_MINUTES.'M'));
    }

    /**
     * Stripe に渡す決済画面の期限。注文の期限から作る。渡した時刻のタイムゾーンのまま返す。
     */
    public static function stripeExpiresAt(DateTimeInterface $holdExpiresAt): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($holdExpiresAt)->add(new DateInterval('PT'.self::STRIPE_EXTRA_MINUTES.'M'));
    }
}
