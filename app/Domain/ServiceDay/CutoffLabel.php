<?php

declare(strict_types=1);

namespace App\Domain\ServiceDay;

use App\Domain\Time\JstDate;
use App\Domain\Time\JstLabel;
use DateInterval;
use DateTimeInterface;

/**
 * 店の締切の決まり（CutoffRule）を、お店の画面と締切を編集する画面に出す字にする（D-67・計画 docs/plan/shop-cutoff.md の C-6・C-8）。
 * 決まりは「前日 12:00」「当日 9:00」「2 日前 18:30」。次のお弁当の日があれば「あした 12/9（水）のお弁当は 12/8（火）12:00 まで」。
 * 「あした」は次のお弁当の日が今日の次の日のときだけ付け、ほかは日付だけ（「12/11（金）のお弁当は…」）。
 */
final class CutoffLabel
{
    /** 何日前かの字（CutoffRule の MIN_DAYS_BEFORE〜MAX_DAYS_BEFORE） */
    private const array DAYS = [0 => '当日', 1 => '前日', 2 => '2 日前'];

    /**
     * 何日前かの字（「当日」「前日」「2 日前」）。
     */
    public static function day(int $daysBefore): string
    {
        return self::DAYS[$daysBefore];
    }

    /**
     * JST の 0:00 からの分を「9:00」「12:30」の形にする（時は 0 で埋めない）。
     */
    public static function time(int $minute): string
    {
        return intdiv($minute, 60).':'.sprintf('%02d', $minute % 60);
    }

    /**
     * 決まりの字（「前日 12:00」）。
     */
    public static function rule(CutoffRule $rule): string
    {
        return self::day($rule->daysBefore).' '.self::time($rule->minute);
    }

    /**
     * お弁当の日（JST の 'Y-m-d'）の n 日前の日付の字（「12/8（火）」）。
     */
    public static function cutoffDate(string $serviceDate, int $daysBefore): string
    {
        return JstLabel::shortDate(JstDate::dateOf(JstDate::minuteOfDaysBefore($serviceDate, $daysBefore, 0)));
    }

    /**
     * 締切の字の頭（「あした 12/9（水）のお弁当は 」）。お弁当の日が今日（JST の 'Y-m-d'）の次の日でなければ日付だけ。
     */
    public static function lead(string $today, string $serviceDate): string
    {
        $tomorrow = JstDate::dateOf(JstDate::startOfDay($today)->add(new DateInterval('P1D')));

        return ($serviceDate === $tomorrow ? 'あした ' : '').JstLabel::shortDate($serviceDate).'のお弁当は ';
    }

    /**
     * 次のお弁当の日の締切の字（「あした 12/9（水）のお弁当は 12/8（火）12:00 まで」）。締切は行の値か、店の決まりで計算した時刻（C-3）。
     */
    public static function until(string $today, string $serviceDate, DateTimeInterface $cutoffAt): string
    {
        // JstDate::dateTimeOf は 'Y-m-d H:i'。空白の前が日付、後ろが時刻
        [$date, $time] = explode(' ', JstDate::dateTimeOf($cutoffAt));
        [$hour, $minute] = explode(':', $time);

        return self::lead($today, $serviceDate).JstLabel::shortDate($date).self::time((int) $hour * 60 + (int) $minute).' まで';
    }
}
