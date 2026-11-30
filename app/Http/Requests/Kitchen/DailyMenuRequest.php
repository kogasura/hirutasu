<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Domain\Text\JpText;
use App\Services\Kitchen\DailyMenuBoard;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * 日替わりの月表の保存（設計書 §6-2 K-6・D-41）。その月の品名をまとめて 1 回で送る。
 * 形: month=YYYY-MM・names[日（Y-m-d）][枠の id]=品名。
 * 品名は前後の空白を落として 1〜50 字・1 行。空は「その日は無し」。
 * 日はその月の日だけ。枠が日替わりの枠かは、店の文脈で DailyMenuBoard が確かめる。
 * 店の id は受けない（店は文脈で決まる・§11-1）。
 */
final class DailyMenuRequest extends FormRequest
{
    /** 品名の長さ */
    private const int NAME_MAX = 50;

    /** 1 行の名前で断る字（制御文字・行と段落の区切り・向きの上書き）。ZWJ は絵文字に要るので通す。 */
    private const string NAME_FORBIDDEN = '/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'month' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! DailyMenuBoard::isOpenMonth($value)) {
                    $fail('月を選び直してください');
                }
            }],
            // 1 か月は 31 日まで
            'names' => ['nullable', 'array', 'max:31'],
            'names.*' => ['array'],
            // 正しくない UTF-8 は先に断る（空と見て、保存した品名を黙って消さない）
            'names.*.*' => ['bail', 'nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                    $fail('品名に使えない字が入っています');
                }
            }, 'max:'.self::NAME_MAX, 'not_regex:'.self::NAME_FORBIDDEN],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'names.array' => '品名を入れ直してください',
            'names.max' => '品名を入れ直してください',
            'names.*.array' => '品名を入れ直してください',
            'names.*.*.string' => '品名を字で入れてください',
            'names.*.*.max' => '品名は '.self::NAME_MAX.' 字までにしてください',
            'names.*.*.not_regex' => '品名に使えない字が入っています',
        ];
    }

    /**
     * 日の鍵がその月の日（Y-m-d）で、枠の鍵が正の整数かを見る。
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $month = $this->month();

            foreach ($this->rawNames() as $date => $cells) {
                if (! self::isDateOf($month, $date)) {
                    $validator->errors()->add('names', 'その月の日だけを入れてください');

                    return;
                }

                foreach (array_keys(is_array($cells) ? $cells : []) as $slotId) {
                    if (! is_int($slotId) || $slotId < 1) {
                        $validator->errors()->add('names', '日替わりの枠を選び直してください');

                        return;
                    }
                }
            }
        }];
    }

    public function month(): string
    {
        return $this->string('month')->toString();
    }

    /**
     * 検証を通った品名。日 → 枠の id → 品名（空は「その日は無し」）。
     *
     * @return array<string, array<int, string>>
     */
    public function names(): array
    {
        $names = [];

        foreach ($this->rawNames() as $date => $cells) {
            if (! is_string($date) || ! is_array($cells)) {
                continue;
            }

            foreach ($cells as $slotId => $name) {
                if (is_int($slotId)) {
                    $names[$date][$slotId] = is_string($name) ? $name : '';
                }
            }
        }

        return $names;
    }

    /**
     * 戻り先。送った月がもう開けない（送る間に月が替わったなど）ときは、今月の月表へ戻す。
     * 直前の URL の月は開けず 404 になり、断りの文が出ないため。
     */
    protected function getRedirectUrl(): string
    {
        $month = $this->input('month');

        if (! is_string($month) || ! DailyMenuBoard::isOpenMonth($month)) {
            return route('kitchen.daily');
        }

        return parent::getRedirectUrl();
    }

    /**
     * 品名の前後の空白を落とす。正しくない UTF-8 は落とさずに残し、検証で断る。
     */
    protected function prepareForValidation(): void
    {
        $names = $this->input('names');

        if (! is_array($names)) {
            return;
        }

        $trimmed = [];

        foreach ($names as $date => $cells) {
            if (! is_array($cells)) {
                $trimmed[$date] = $cells;

                continue;
            }

            $trimmed[$date] = array_map(fn (mixed $name): mixed => is_string($name) && mb_check_encoding($name, 'UTF-8') ? JpText::trim($name) : $name, $cells);
        }

        $this->merge(['names' => $trimmed]);
    }

    /**
     * @return array<mixed>
     */
    private function rawNames(): array
    {
        $names = $this->input('names');

        return is_array($names) ? $names : [];
    }

    /**
     * その月の本当にある日の 'Y-m-d' か。
     */
    private static function isDateOf(string $month, mixed $date): bool
    {
        if (! is_string($date) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $m) !== 1) {
            return false;
        }

        return str_starts_with($date, $month.'-') && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
