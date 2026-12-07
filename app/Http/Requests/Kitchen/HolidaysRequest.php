<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Http\Requests\Kitchen\Concerns\ChecksCalendarMonth;
use App\Services\Kitchen\ClosureCalendar;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 祝日をまとめて休みにする入力（設計書 §6-2 K-9・§13-2・D-63）。お店の画面のカレンダーの下の口から送る。店の id は受けない（店はログインの店の文脈で決まる）。
 * month（'Y-m'）。祝日の表にある年だけ。
 * 断ったら 422（画面の form は hidden の値だけなので、欄の下に出す字が無い）。
 */
final class HolidaysRequest extends FormRequest
{
    use ChecksCalendarMonth;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['month' => [...$this->monthRules('required'), $this->holidaysKnown(...)]];
    }

    protected function failedValidation(Validator $validator): never
    {
        abort(422);
    }

    /** 祝日の表にある年か */
    private function holidaysKnown(string $attribute, mixed $value, Closure $fail): void
    {
        if (self::isMonth($value) && ClosureCalendar::holidays($value) === null) {
            $fail('この月の祝日はまだ分かりません');
        }
    }
}
