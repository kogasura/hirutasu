<?php

declare(strict_types=1);

namespace App\Domain\Calendar;

use InvalidArgumentException;
use OutOfRangeException;

/**
 * 日本の祝日の表（設計書 §6-2 K-9・§14-2）。
 *
 * 祝日は計算で除かない。休業日として登録した日だけを除く（H-11）。
 * この表は、月を開く前に祝日を休業日の候補として出すために使う。
 *
 * 出典は内閣府「国民の祝日」の CSV（元の jp-holidays.ts の表をそのまま写した）。
 * 年に 1 回、翌年の分を足す。表に無い年を聞かれたら例外を投げる（黙って空を返さない）。
 */
final class JpHolidays
{
    /** @var array<string, string> 'Y-m-d' => 祝日の名前。日付の順に並べる。 */
    private const HOLIDAYS = [
        '2026-01-01' => '元日',
        '2026-01-12' => '成人の日',
        '2026-02-11' => '建国記念の日',
        '2026-02-23' => '天皇誕生日',
        '2026-03-20' => '春分の日',
        '2026-04-29' => '昭和の日',
        '2026-05-03' => '憲法記念日',
        '2026-05-04' => 'みどりの日',
        '2026-05-05' => 'こどもの日',
        '2026-05-06' => '休日',
        '2026-07-20' => '海の日',
        '2026-08-11' => '山の日',
        '2026-09-21' => '敬老の日',
        '2026-09-22' => '休日',
        '2026-09-23' => '秋分の日',
        '2026-10-12' => 'スポーツの日',
        '2026-11-03' => '文化の日',
        '2026-11-23' => '勤労感謝の日',
        '2027-01-01' => '元日',
        '2027-01-11' => '成人の日',
        '2027-02-11' => '建国記念の日',
        '2027-02-23' => '天皇誕生日',
        '2027-03-21' => '春分の日',
        '2027-03-22' => '休日',
        '2027-04-29' => '昭和の日',
        '2027-05-03' => '憲法記念日',
        '2027-05-04' => 'みどりの日',
        '2027-05-05' => 'こどもの日',
        '2027-07-19' => '海の日',
        '2027-08-11' => '山の日',
        '2027-09-20' => '敬老の日',
        '2027-09-23' => '秋分の日',
        '2027-10-11' => 'スポーツの日',
        '2027-11-03' => '文化の日',
        '2027-11-23' => '勤労感謝の日',
    ];

    /**
     * その月の祝日を、日付の順に返す。土日に当たる祝日も入れる。
     *
     * @return array<string, string> 'Y-m-d' => 祝日の名前
     *
     * @throws OutOfRangeException 表に無い年か、1〜12 の外の月のとき
     */
    public static function inMonth(int $year, int $month): array
    {
        self::assertCovered($year, $month);

        $prefix = sprintf('%04d-%02d-', $year, $month);

        return array_filter(
            self::HOLIDAYS,
            static fn (string $date): bool => str_starts_with($date, $prefix),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * その日が祝日かどうか。
     *
     * @param  string  $ymd  'Y-m-d' の形の日付
     *
     * @throws InvalidArgumentException 'Y-m-d' の形でない、または無い日付のとき
     * @throws OutOfRangeException 表に無い年のとき
     */
    public static function isHoliday(string $ymd): bool // @phpstan-ignore shipmonk.deadMethod (祝日の表の引き方の試験（JpHolidaysTest）だけが使う。tests は PHPStan で読まない)
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $ymd, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException("日付の形が正しくありません: {$ymd}");
        }

        self::assertCovered((int) $m[1], (int) $m[2]);

        return array_key_exists($ymd, self::HOLIDAYS);
    }

    /**
     * 表の最後の祝日の日（'Y-m-d'）。
     *
     * 引ける範囲は年の単位で、最後の年の 12-31 まで。
     * 表示できる月かどうかの判定には使わない（inMonth の例外で判定する）。
     */
    public static function coveredUntil(): string // @phpstan-ignore shipmonk.deadMethod (試験（JpHolidaysTest・ClosuresTest）が表の外の年を決めるのに使う。tests は PHPStan で読まない)
    {
        return array_key_last(self::HOLIDAYS);
    }

    /**
     * @throws OutOfRangeException 表に無い年か、1〜12 の外の月のとき
     */
    private static function assertCovered(int $year, int $month): void
    {
        if ($month < 1 || $month > 12) {
            throw new OutOfRangeException("月は 1 から 12 です: {$month}");
        }

        // 年の範囲は表の最初と最後の日から出す。表は日付の順に並べてある。
        $firstYear = (int) substr(array_key_first(self::HOLIDAYS), 0, 4);
        $lastYear = (int) substr(array_key_last(self::HOLIDAYS), 0, 4);

        if ($year < $firstYear || $year > $lastYear) {
            throw new OutOfRangeException(
                "祝日の表に {$year} 年はありません。表は {$firstYear} 年から {$lastYear} 年までです。"
            );
        }
    }
}
