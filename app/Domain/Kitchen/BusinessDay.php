<?php

declare(strict_types=1);

namespace App\Domain\Kitchen;

use App\Domain\Time\JstDate;
use InvalidArgumentException;

/**
 * その日に店が営業するか（設計書 §6-2 K-9・Q-04・D-63）。決めるのはここの 1 か所。
 * 日ごとの例外（kitchen_closures.is_open）があれば例外が正、無ければ毎週の決まり（kitchens.business_weekdays）。
 * 注文の有無（D-45 の「注文のある日は受付を続ける」）は見ない。それは ServiceCalendar が足す。
 */
final class BusinessDay
{
    /**
     * @param  int  $businessWeekdayBits  kitchens.business_weekdays（0〜127）
     * @param  bool|null  $exception  その日の例外（true＝臨時営業・false＝臨時休業・行が無ければ null）
     * @param  string  $date  JST の日付（'Y-m-d'）
     *
     * @throws InvalidArgumentException 日付の形が 'Y-m-d' でないとき・営業する曜日のビットが 0〜127 の外のとき
     */
    public static function isOpen(int $businessWeekdayBits, ?bool $exception, string $date): bool
    {
        $weekly = BusinessWeekdays::fromBits($businessWeekdayBits)->has(JstDate::isoWeekdayOf($date));

        return $exception ?? $weekly;
    }
}
