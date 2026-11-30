<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Services\Kitchen\ClosureCalendar;
use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * 休業日の画面の入力（設計書 §6-2 K-9・§13-2）。店の id は受けない（店はログインの店の文脈で決まる）。
 * route ごとに受ける物が違う。
 *   kitchen.closures（GET）: month（'Y-m'・省けば今月）。
 *   kitchen.closures.toggle: date（'Y-m-d'）と closed（1＝休業日にする・0＝外す）。押し直しても同じ形になる。
 *   kitchen.closures.holidays: month（'Y-m'）。祝日の表にある年だけ。
 * 月は今月から ClosureCalendar::MONTHS_AHEAD か月先まで。日はその中で、今日より前でない日だけ（JST）。
 * 断ったら、GET は今月の月表へ戻し、POST は 422（画面の form は hidden の値だけなので、欄の下に出す字が無い）。
 */
final class ClosureMonthRequest extends FormRequest
{
    private const string MONTH_FORMAT = '/\A\d{4}-(0[1-9]|1[0-2])\z/';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        if ($this->routeIs('kitchen.closures.toggle')) {
            return [
                'date' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:'.ClosureCalendar::today(), 'before_or_equal:'.self::lastDay()],
                'closed' => ['required', 'in:0,1'],
            ];
        }

        return [
            'month' => [
                $this->routeIs('kitchen.closures.holidays') ? 'required' : 'nullable',
                'string',
                'regex:'.self::MONTH_FORMAT,
                $this->inRange(...),
            ],
        ];
    }

    /** 見る月（'Y-m'）。GET で省けば今月 */
    public function month(): string
    {
        $month = $this->input('month');

        return is_string($month) ? $month : ClosureCalendar::firstMonth();
    }

    /** 変える日（'Y-m-d'） */
    public function closureDate(): string
    {
        return $this->string('date')->toString();
    }

    /** 休業日にするか */
    public function closed(): bool
    {
        return $this->boolean('closed');
    }

    protected function failedValidation(Validator $validator): never
    {
        if ($this->isMethod('GET')) {
            throw new HttpResponseException(redirect()->route('kitchen.closures'));
        }

        abort(422);
    }

    /**
     * 月が開ける範囲にあるか。まとめて入れる口は、祝日の表にある年だけ。
     */
    private function inRange(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match(self::MONTH_FORMAT, $value) !== 1) {
            return;
        }

        // 'Y-m' の字は、字の順で比べれば月の順になる
        if ($value < ClosureCalendar::firstMonth() || $value > ClosureCalendar::lastMonth()) {
            $fail('開けない月です');

            return;
        }

        if ($this->routeIs('kitchen.closures.holidays') && ClosureCalendar::holidays($value) === null) {
            $fail('この月の祝日はまだ分かりません');
        }
    }

    /** 変えられる最後の日（最後の月の終わり・'Y-m-d'） */
    private static function lastDay(): string
    {
        return (new DateTimeImmutable(ClosureCalendar::lastMonth().'-01'))->format('Y-m-t');
    }
}
