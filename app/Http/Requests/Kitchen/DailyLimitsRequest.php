<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Domain\Menu\DailyLimit;
use App\Domain\Text\JpText;
use App\Models\MenuItem;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 品目ごとの 1 日の上限をまとめて保存する入力（設計書 §6-2 K-10・§6-5・D-65・計画 docs/plan/menu-daily-limit.md の L-6・L-8）。
 * limits[<品目の id>]。空は上限なし（null）、0〜DailyLimit::MAX の整数。店の id は受けない（店は文脈で決まる）。
 * 店の品目かどうかはここで見ない（MenuService::saveDailyLimits が店の文脈の中で引き、引けない id は無視する）。
 * 断ったら「明日」の画面に戻し、欄の下に「{品名}の上限は 0〜DailyLimit::MAX の整数で入れてください」を出す。
 */
final class DailyLimitsRequest extends FormRequest
{
    /** 1 回に送れる品目の数（並び順の口 MenuOrderRequest と同じ） */
    private const int LIMITS_MAX = 200;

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
            'limits' => ['required', 'array', 'max:'.self::LIMITS_MAX],
            // 符号・小数・空白を通さないように、数字だけかを先に見る（配列は regex が断る）
            'limits.*' => ['nullable', 'regex:/\A[0-9]+\z/', 'numeric', 'between:0,'.DailyLimit::MAX],
        ];
    }

    /**
     * 欄ごとの文は品名を入れる（品名は店の文脈の品目から引く。引けない id は品名を入れない）。
     * 品目ごとの文を、配列ごとの文と * の文より先に置く（文は前から当てる）。
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $range = '0〜'.DailyLimit::MAX.' の整数で入れてください';
        $messages = [];

        foreach (MenuItem::query()->whereIn('id', array_keys($this->limits()))->get(['id', 'name']) as $item) {
            $messages['limits.'.$item->id] = $item->name.'の上限は '.$range;
        }

        return [
            ...$messages,
            'limits.required' => '上限を入れ直してください',
            'limits.array' => '上限を入れ直してください',
            'limits.max' => '上限を入れ直してください',
            'limits.*' => '上限は '.$range,
        ];
    }

    /**
     * 送られた上限（品目の id → 上限・空は null）。品目の id の形でないキーは外す。検証を通った後は値が 0〜MAX の整数か null。
     *
     * @return array<int, int|null>
     */
    public function limits(): array
    {
        $limits = [];
        $sent = $this->input('limits');

        foreach (is_array($sent) ? $sent : [] as $id => $value) {
            if (is_int($id) && $id > 0) {
                $limits[$id] = is_numeric($value) ? (int) $value : null;
            }
        }

        return $limits;
    }

    /**
     * 値の前後の空白を落とし、全角の数字を半角にする。何も残らなければ空（null）にする。
     */
    protected function prepareForValidation(): void
    {
        $sent = $this->input('limits');

        if (! is_array($sent)) {
            return;
        }

        $this->merge(['limits' => array_map(static function (mixed $value): mixed {
            if (! is_string($value)) {
                return $value;
            }

            $value = mb_convert_kana(JpText::trim($value), 'n', 'UTF-8');

            return $value === '' ? null : $value;
        }, $sent)]);
    }
}
