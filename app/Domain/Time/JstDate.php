<?php

declare(strict_types=1);

namespace App\Domain\Time;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * 時刻を JST の日付に直す 1 か所（設計書 §8）。
 * アプリも DB も UTC で持ち、お弁当の日などの JST の日付はここで決める。
 */
final class JstDate
{
    private const TIMEZONE = 'Asia/Tokyo';

    /**
     * その時刻の JST の日付を 'Y-m-d' で返す。
     * DATE の列のキャスト（UTC の 00:00）を渡しても、同じ日になる（JST の 09:00）。
     */
    public static function dateOf(DateTimeInterface $instant): string
    {
        return self::inJst($instant)->format('Y-m-d');
    }

    /**
     * その時刻の JST の日時を 'Y-m-d H:i' で返す（メールなどに出す字）。
     */
    public static function dateTimeOf(DateTimeInterface $instant): string
    {
        return self::inJst($instant)->format('Y-m-d H:i');
    }

    /**
     * その時刻の JST の時刻を 'H:i' で返す（デプロイの出さない窓・D-67）。
     */
    public static function timeOf(DateTimeInterface $instant): string
    {
        return self::inJst($instant)->format('H:i');
    }

    /**
     * JST の日付（'Y-m-d'）の 00:00 の時刻を UTC で返す。形が違えば例外を投げる。
     * 例: '2026-11-30' は UTC の 2026-11-29 15:00:00。
     */
    public static function startOfDay(string $date): DateTimeImmutable
    {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone(self::TIMEZONE));

        if ($start === false || $start->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('日付は Y-m-d の形で渡してください。');
        }

        return $start->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * JST の日付（'Y-m-d'）の曜日を ISO の番号（月＝1〜日＝7）で返す。形が違えば例外を投げる。
     */
    public static function isoWeekdayOf(string $date): int
    {
        return (int) self::inJst(self::startOfDay($date))->format('N');
    }

    /**
     * JST の日付（'Y-m-d'）の n 日前の、JST の 0:00 から m 分の時刻を UTC で返す。形が違えば例外を投げる。
     * 例: '2026-12-01' の 1 日前の 720 分（12:00）は UTC の 2026-11-30 03:00:00。
     * 日と分の範囲は呼び手（CutoffRule）が守る。
     *
     * @param  int  $daysBefore  何日前か（0 以上）
     * @param  int  $minute  JST の 0:00 からの分（0〜1439）
     */
    public static function minuteOfDaysBefore(string $date, int $daysBefore, int $minute): DateTimeImmutable
    {
        return self::inJst(self::startOfDay($date))
            ->sub(new DateInterval("P{$daysBefore}D"))
            ->setTime(intdiv($minute, 60), $minute % 60)
            ->setTimezone(new DateTimeZone('UTC'));
    }

    private static function inJst(DateTimeInterface $instant): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($instant)->setTimezone(new DateTimeZone(self::TIMEZONE));
    }
}
