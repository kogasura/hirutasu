<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Domain\Menu\TaxCategory;
use App\Domain\Text\JpText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 品目の追加と直しの入力（設計書 §6-2 K-5）。
 * 品名は前後の空白を落として 1〜50 字・1 行。値段は円の整数（税込）で 0〜100,000。
 * 税の区分は送られなければ飲食料品（REDUCED）。並び順は空なら 0。
 * 店の id は受けない（店は文脈で決まる・§11-1）。
 */
final class MenuItemRequest extends FormRequest
{
    /** 品名の長さ */
    private const int NAME_MAX = 50;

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
            // 改行・タブなどの制御文字は断る（1 行の品名にする）
            'name' => ['required', 'string', 'max:'.self::NAME_MAX, 'not_regex:/\p{Cc}/u'],
            // 符号・小数・空白を通さないように、数字だけかを先に見る
            'unit_price' => ['required', 'regex:/\A[0-9]{1,6}\z/', 'numeric', 'between:0,100000'],
            'tax_category' => ['required', Rule::enum(TaxCategory::class)],
            'sort_order' => ['nullable', 'regex:/\A[0-9]{1,4}\z/', 'numeric', 'between:0,9999'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => '品名を入れてください',
            'name.string' => '品名を入れてください',
            'name.max' => '品名は '.self::NAME_MAX.' 字までにしてください',
            'name.not_regex' => '品名は 1 行で入れてください',
            'unit_price.required' => '値段を入れてください',
            'unit_price.regex' => '値段を数字で入れてください',
            'unit_price.numeric' => '値段を数字で入れてください',
            'unit_price.between' => '値段は 0〜100,000 円にしてください',
            'tax_category.required' => '税の区分を選んでください',
            'tax_category.enum' => '税の区分を選んでください',
            'sort_order.regex' => '並び順は 0〜9999 の数字で入れてください',
            'sort_order.numeric' => '並び順は 0〜9999 の数字で入れてください',
            'sort_order.between' => '並び順は 0〜9999 の数字で入れてください',
        ];
    }

    /**
     * 検証を通った値。
     *
     * @return array{name: string, unit_price: int, tax_category: TaxCategory, sort_order: int}
     */
    public function item(): array
    {
        return [
            'name' => $this->string('name')->toString(),
            'unit_price' => $this->integer('unit_price'),
            'tax_category' => $this->enum('tax_category', TaxCategory::class) ?? TaxCategory::Reduced,
            'sort_order' => $this->integer('sort_order'),
        ];
    }

    /**
     * 品名の前後の空白を落とす。値段と並び順は全角の数字と桁の区切り（, ，）を直してから見る。
     */
    protected function prepareForValidation(): void
    {
        $merge = [];

        $name = $this->input('name');
        if (is_string($name)) {
            $merge['name'] = JpText::trim($name);
        }

        foreach (['unit_price', 'sort_order'] as $key) {
            $value = $this->input($key);
            if (is_string($value)) {
                $merge[$key] = self::digits($value);
            }
        }

        if (! $this->has('tax_category')) {
            $merge['tax_category'] = TaxCategory::Reduced->value;
        }

        $this->merge($merge);
    }

    /**
     * 全角の数字を半角にし、桁の区切りと前後の空白を落とす。
     */
    private static function digits(string $value): string
    {
        return str_replace([',', '，'], '', mb_convert_kana(JpText::trim($value), 'n', 'UTF-8'));
    }
}
