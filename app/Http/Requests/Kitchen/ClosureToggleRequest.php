<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Services\Kitchen\ClosureCalendar;
use DateTimeImmutable;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 1 日を休業日にする・外す入力（設計書 §6-2 K-9・§13-2）。店の id は受けない（店はログインの店の文脈で決まる）。
 * date（'Y-m-d'）と closed（1＝休業日にする・0＝外す）。押し直しても同じ形になる。
 * 日は今日から ClosureCalendar::MONTHS_AHEAD か月先の月の終わりまで（JST）。
 * 断ったら 422（画面の form は hidden の値だけなので、欄の下に出す字が無い）。
 */
final class ClosureToggleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:'.ClosureCalendar::today(), 'before_or_equal:'.self::lastDay()],
            'closed' => ['required', 'in:0,1'],
        ];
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
        abort(422);
    }

    /** 変えられる最後の日（最後の月の終わり・'Y-m-d'） */
    private static function lastDay(): string
    {
        return (new DateTimeImmutable(ClosureCalendar::lastMonth().'-01'))->format('Y-m-t');
    }
}
