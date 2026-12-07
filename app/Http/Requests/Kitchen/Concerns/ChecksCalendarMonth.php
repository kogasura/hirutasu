<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen\Concerns;

use App\Services\Kitchen\ClosureCalendar;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 営業日のカレンダーで受ける月（'Y-m'）の検査（設計書 §6-2 K-9・§13-2・D-63）。
 * 月は今月から ClosureCalendar::MONTHS_AHEAD か月先まで（JST）。
 *
 * @phpstan-require-extends FormRequest
 */
trait ChecksCalendarMonth
{
    private const string MONTH_FORMAT = '/\A\d{4}-(0[1-9]|1[0-2])\z/';

    /** 見る月（'Y-m'）。省けば今月 */
    public function month(): string
    {
        $month = $this->input('month');

        return is_string($month) ? $month : ClosureCalendar::firstMonth();
    }

    /**
     * month の規則。$presence は 'required' か 'nullable'。
     *
     * @return list<mixed>
     */
    private function monthRules(string $presence): array
    {
        return [$presence, 'string', 'regex:'.self::MONTH_FORMAT, $this->monthInRange(...)];
    }

    /**
     * 月の形が正しいか（形が違えば regex が断る）。
     *
     * @phpstan-assert-if-true string $value
     */
    private static function isMonth(mixed $value): bool
    {
        return is_string($value) && preg_match(self::MONTH_FORMAT, $value) === 1;
    }

    /** 月が開ける範囲にあるか */
    private function monthInRange(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::isMonth($value)) {
            return;
        }

        // 'Y-m' の字は、字の順で比べれば月の順になる
        if ($value < ClosureCalendar::firstMonth() || $value > ClosureCalendar::lastMonth()) {
            $fail('開けない月です');
        }
    }
}
