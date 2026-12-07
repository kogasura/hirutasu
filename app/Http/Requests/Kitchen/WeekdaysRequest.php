<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Domain\Kitchen\BusinessWeekdays;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 毎週の休みの入力（設計書 §6-2 K-9・§13-2・D-63）。店の id は受けない（店はログインの店の文脈で決まる）。
 * closed_weekdays は休む曜日の ISO の番号（月＝1〜日＝7）。1 つも選ばなければ送られない（どの曜日も営業）。
 */
final class WeekdaysRequest extends FormRequest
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
            'closed_weekdays' => ['nullable', 'array', 'max:7'],
            'closed_weekdays.*' => ['required', 'regex:/\A[1-7]\z/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'closed_weekdays' => '休む曜日を選び直してください',
            'closed_weekdays.*' => '休む曜日を選び直してください',
        ];
    }

    /**
     * 営業する曜日のビット（kitchens.business_weekdays）。休む曜日を除いた残り。確かめた後だけ呼ぶ。
     */
    public function businessWeekdays(): int
    {
        /** @var array<string> $days 値は検証で 1〜7 の数字の字だけになっている */
        $days = (array) $this->input('closed_weekdays', []);
        $closed = BusinessWeekdays::fromIsoDays(array_values(array_map(intval(...), $days)))->toBits();

        return BusinessWeekdays::fromIsoDays(range(1, 7))->toBits() & ~$closed;
    }
}
