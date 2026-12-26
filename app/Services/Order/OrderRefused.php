<?php

declare(strict_types=1);

namespace App\Services\Order;

use DateTimeImmutable;
use DomainException;

/**
 * 注文を作らなかったときの例外（OrderPlacement・M3 の計画 PR-8）。どの理由でも、お金は動いていない。
 * reason は下の定数のどれか。ENDED のときだけ orderingEndsAt（その日の受付終了・UTC）を持つ。
 * OVER_DAILY_LIMIT のときだけ itemName（品名）と remaining（その日の残り・0 は売り切れ）を持つ。
 */
final class OrderRefused extends DomainException
{
    /** Stripe の 3 つの env がそろっていない（M3 の計画 A-10。一律の「ただいま受け付けていません」） */
    public const string UNAVAILABLE = 'unavailable';

    /** その日の受付が終わった（受付終了＝締切の 15 分前を過ぎた・締めた） */
    public const string ENDED = 'ended';

    /** 受付中の日でない（営業しない日・休業日・今日より前・6 日先か 5 件より先） */
    public const string NOT_ACCEPTING = 'not_accepting';

    /** 選んだ品目に、その店のその日に頼めない物がある（休みにした・消した・別の店） */
    public const string MENU_CHANGED = 'menu_changed';

    /** 合計の金額が受ける範囲（ChargeableAmount・50〜99,999,999 円）の外 */
    public const string AMOUNT_OUT_OF_RANGE = 'amount_out_of_range';

    /** QR・現場・店・売り手の版が、もう有効でない（呼ぶ側は一律 404） */
    public const string GONE = 'gone';

    /** 決済画面を作れなかった（注文は EXPIRED にした） */
    public const string CHECKOUT_FAILED = 'checkout_failed';

    /** tx1 がロックの取り合いで戻った（1213 を 1 回やり直しても戻った・1205。注文の行は残っていない） */
    public const string BUSY = 'busy';

    /** 選んだ品目に、その日の残り（品目ごとの 1 日の上限・D-65）より多く頼んだ物がある */
    public const string OVER_DAILY_LIMIT = 'over_daily_limit';

    private function __construct(
        public readonly string $reason,
        public readonly string $serviceDate,
        public readonly ?DateTimeImmutable $orderingEndsAt = null,
        public readonly ?string $itemName = null,
        public readonly ?int $remaining = null,
    ) {
        parent::__construct("注文を作りませんでした（{$reason}）。");
    }

    public static function because(string $reason, string $serviceDate): self
    {
        return new self($reason, $serviceDate);
    }

    public static function ended(string $serviceDate, DateTimeImmutable $orderingEndsAt): self
    {
        return new self(self::ENDED, $serviceDate, $orderingEndsAt);
    }

    public static function overDailyLimit(string $serviceDate, string $itemName, int $remaining): self
    {
        return new self(self::OVER_DAILY_LIMIT, $serviceDate, null, $itemName, $remaining);
    }
}
