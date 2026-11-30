<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use App\Domain\Text\JpText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 店の写真の枠の入力（設計書 Q-25・§10-3 の kitchens.image_quota）。0〜500 の整数。
 * 今の写真の数より小さくできないことは、店の行を握ったまま数える KitchenCompliance::setImageQuota が見る。
 */
final class ImageQuotaRequest extends FormRequest
{
    /** 枠の上限 */
    public const int MAX = 500;

    /** 運営者の組の route だけで使う（ログインは auth:operator が見る） */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            // numeric を先に置く。true は integer と between を通ってしまうが、numeric で断れる
            'image_quota' => ['required', 'bail', 'numeric', 'integer', 'between:0,'.self::MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'image_quota.required' => '写真の枠を入れてください',
            'image_quota.numeric' => '写真の枠は 0〜'.self::MAX.' の整数で入れてください',
            'image_quota.integer' => '写真の枠は 0〜'.self::MAX.' の整数で入れてください',
            'image_quota.between' => '写真の枠は 0〜'.self::MAX.' の整数で入れてください',
        ];
    }

    /**
     * 検証の前に、前後の空白を落とし、日本語のキーボードで打った全角の数字を半角にする。
     * 正しくない UTF-8 は触らずに残し、numeric で断る。
     */
    protected function prepareForValidation(): void
    {
        $value = $this->input('image_quota');

        if (is_string($value) && mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_kana(JpText::trim($value), 'n', 'UTF-8');
            $this->merge(['image_quota' => $value === '' ? null : $value]);
        }
    }

    public function quota(): int
    {
        return $this->integer('image_quota');
    }
}
