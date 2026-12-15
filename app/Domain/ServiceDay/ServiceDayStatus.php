<?php

declare(strict_types=1);

namespace App\Domain\ServiceDay;

/**
 * お弁当の日の状態（設計書 §5-3・§10-3）。
 * 値は service_days.status の CHECK と同じ。値を足すときは CHECK も作り直す。
 * 遷移は OPEN → CLOSED → DISPATCHED（発注を確定した）だけ。逆へ戻さない。飛び越し（OPEN → DISPATCHED）もしない。
 */
enum ServiceDayStatus: string
{
    case Open = 'OPEN';
    case Closed = 'CLOSED';
    case Dispatched = 'DISPATCHED';

    /**
     * この状態から $to へ進めてよいか（遷移の表）。同じ状態のままも false。
     */
    public function canAdvanceTo(self $to): bool // @phpstan-ignore shipmonk.deadMethod (お弁当の日の遷移の表（設計書 §5-3）。締めと発注の確定（M4）で使う。今は ServiceDayStatusTest だけが使う)
    {
        return match ($this) {
            self::Open => $to === self::Closed,
            self::Closed => $to === self::Dispatched,
            self::Dispatched => false,
        };
    }
}
