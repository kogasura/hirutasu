<?php

declare(strict_types=1);

namespace App\Domain\ServiceDay;

use App\Domain\Time\JstDate;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * 締めと発注の知らせ（hirutasu:cutoff）で、そのお弁当の日を今どうするかの判定（設計書 §6-4 S-1 と柵 1〜3）。純粋な関数だけを持つ。
 *
 * - 締切の前は待つ（締切ちょうどは締めの側）。
 * - 締切の後で、決済の途中（PENDING）の注文が残っていれば、締切から 20 分までは待つ。20 分ちょうどで締める。
 *   20 分は、受付終了（締切の 15 分前）の直前に作った注文の決済画面（Stripe の期限は作成から 31 分）が閉じる 16 分に、余裕の 4 分を足した。
 * - 自動では送らない（TooLate・日は OPEN のまま人が見る）:
 *   1. お弁当の日が今日（JST）より前。
 *   2. 締切から 12 時間を過ぎた（12 時間ちょうどは過ぎた側）。
 *   3. お弁当の日の正午（JST）を過ぎた（正午ちょうどは過ぎた側）。締切＋20 分が正午より前の日にだけ当てる
 *      （当日の昼より後に締める店では、締切ちょうどでも正午を過ぎているため）。
 */
enum DispatchWindow
{
    /** まだ締めない（締切の前か、PENDING が残っていて締切から 20 分の前） */
    case Wait;

    /** 締めて、発注の知らせを送る */
    case Close;

    /** 自動で送れる時を過ぎた */
    case TooLate;

    /** PENDING が残っているときに、締切から待つ分 */
    public const int GRACE_MINUTES = 20;

    /** 締切から、自動で送ってよい時間 */
    public const int MAX_LATE_HOURS = 12;

    /** お弁当の日の正午（JST の 0:00 からの分） */
    private const int NOON_MINUTE = 720;

    /**
     * @param  string  $serviceDate  お弁当の日（JST の 'Y-m-d'）
     * @param  DateTimeInterface  $cutoffAt  締切
     * @param  DateTimeInterface  $now  今の時刻
     * @param  bool  $hasPending  その日に決済の途中（PENDING）の注文があるか
     */
    public static function decide(string $serviceDate, DateTimeInterface $cutoffAt, DateTimeInterface $now, bool $hasPending): self
    {
        $cutoff = DateTimeImmutable::createFromInterface($cutoffAt);
        $current = DateTimeImmutable::createFromInterface($now);

        if ($current < $cutoff) {
            return self::Wait;
        }

        $graceEnds = $cutoff->add(new DateInterval('PT'.self::GRACE_MINUTES.'M'));
        $noon = JstDate::minuteOfDaysBefore($serviceDate, 0, self::NOON_MINUTE);

        if ($serviceDate < JstDate::dateOf($current)
            || $current >= $cutoff->add(new DateInterval('PT'.self::MAX_LATE_HOURS.'H'))
            || ($graceEnds < $noon && $current >= $noon)) {
            return self::TooLate;
        }

        return $hasPending && $current < $graceEnds ? self::Wait : self::Close;
    }
}
