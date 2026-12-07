<?php

declare(strict_types=1);

namespace App\Domain\ServiceDay;

use InvalidArgumentException;

/**
 * 店の締切の決まり（D-67・計画 docs/plan/shop-cutoff.md の C-1・C-2）。お弁当の日の何日前の、JST の 0:00 から何分の時刻か。
 * kitchens.cutoff_days_before と kitchens.cutoff_minute の値（範囲は列の CHECK と同じ）。範囲の外は作れない。
 */
final readonly class CutoffRule
{
    /** 何日前か（当日＝0〜2 日前） */
    public const int MIN_DAYS_BEFORE = 0;

    public const int MAX_DAYS_BEFORE = 2;

    /** 時刻は JST の 0:00 からの分（6:00〜20:00） */
    public const int MIN_MINUTE = 360;

    public const int MAX_MINUTE = 1200;

    /** 時刻は 30 分ごと */
    public const int MINUTE_STEP = 30;

    /**
     * @throws InvalidArgumentException 範囲の外のとき
     */
    public function __construct(
        public int $daysBefore,
        public int $minute,
    ) {
        if ($daysBefore < self::MIN_DAYS_BEFORE || $daysBefore > self::MAX_DAYS_BEFORE) {
            throw new InvalidArgumentException('締切は当日から 2 日前までです。');
        }

        if ($minute < self::MIN_MINUTE || $minute > self::MAX_MINUTE || $minute % self::MINUTE_STEP !== 0) {
            throw new InvalidArgumentException('締切の時刻は 6:00 から 20:00 の 30 分ごとです。');
        }
    }

    /**
     * 既定の決まり（前日 12:00・列の既定と同じ）。
     */
    public static function default(): self // @phpstan-ignore shipmonk.deadMethod (列の既定と同じ値。CutoffPolicyTest と ServiceCalendarTest が使う。アプリは店の列から作る)
    {
        return new self(1, 720);
    }
}
