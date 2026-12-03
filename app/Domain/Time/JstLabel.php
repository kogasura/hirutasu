<?php

declare(strict_types=1);

namespace App\Domain\Time;

use DateTimeInterface;

/**
 * JST の日付と時刻を、画面に出す短い字にする（「12/3（木）」「12/3（木）11:45」「明日」）。
 * JST への変換は JstDate に任せ、ここは字の形だけを決める。
 */
final class JstLabel
{
    /** 曜日の字（ISO の番号 → 字） */
    private const array WEEKDAYS = [1 => '月', 2 => '火', 3 => '水', 4 => '木', 5 => '金', 6 => '土', 7 => '日'];

    /** 今日から何日先かの呼び方（無い日は出さない） */
    private const array WHEN = [1 => '明日', 2 => 'あさって'];

    /**
     * JST の日付（'Y-m-d'）を「12/3（木）」の形にする。
     */
    public static function shortDate(string $date): string
    {
        [, $month, $day] = explode('-', $date);

        return (int) $month.'/'.(int) $day.'（'.self::WEEKDAYS[JstDate::isoWeekdayOf($date)].'）';
    }

    /**
     * 時刻を JST の「12/2（水）11:45」の形にする。
     */
    public static function shortDateTime(DateTimeInterface $instant): string
    {
        // JstDate::dateTimeOf は 'Y-m-d H:i'。空白の前が日付、後ろが時刻
        [$date, $time] = explode(' ', JstDate::dateTimeOf($instant));

        return self::shortDate($date).$time;
    }

    /**
     * 今日（JST の 'Y-m-d'）から何日離れているかで決める、その日の呼び方（明日・あさって）。ほかは null。
     */
    public static function when(string $today, string $date): ?string
    {
        return self::WHEN[(int) JstDate::startOfDay($today)->diff(JstDate::startOfDay($date))->days] ?? null;
    }
}
