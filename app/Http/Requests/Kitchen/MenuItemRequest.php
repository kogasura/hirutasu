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
 * 税の区分は、足すときだけ送られなければ飲食料品（REDUCED）。直すときは必須（黙って税率を変えない）。並び順は空なら 0。
 * 日替わりの枠の印（is_daily）は 1 か 0。足すときだけ送られなければ枠にしない。直すときは必須（黙って枠を外さない）。
 * form は hidden の 0 と checkbox の 1 で必ず送る（K-6）。
 * 店の id は受けない（店は文脈で決まる・§11-1）。
 */
final class MenuItemRequest extends FormRequest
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
            // 改行・タブ・行の区切り・向きの上書きは断る（1 行の品名にする）
            'name' => ['required', 'string', 'max:'.self::NAME_MAX, 'not_regex:'.self::NAME_FORBIDDEN],
            // 符号・小数・空白を通さないように、数字だけかを先に見る
            'unit_price' => ['required', 'regex:/\A[0-9]+\z/', 'numeric', 'between:0,100000'],
            'tax_category' => ['required', Rule::enum(TaxCategory::class)],
            'sort_order' => ['nullable', 'regex:/\A[0-9]+\z/', 'numeric', 'between:0,9999'],
            'is_daily' => ['required', 'in:0,1'],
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
            'name.not_regex' => '品名に使えない字が入っています',
            'unit_price.required' => '値段を入れてください',
            'unit_price.regex' => '値段は 0〜100,000 円の整数で入れてください',
            'unit_price.numeric' => '値段は 0〜100,000 円の整数で入れてください',
            'unit_price.between' => '値段は 0〜100,000 円の整数で入れてください',
            'tax_category' => '税の区分を選んでください',
            'sort_order' => '並び順は 0〜9999 の整数で入れてください',
            'is_daily' => '日替わりの枠にするかを選び直してください',
        ];
    }

    /**
     * 検証を通った値。
     *
     * @return array{name: string, unit_price: int, tax_category: TaxCategory, sort_order: int, is_daily: bool}
     */
    public function item(): array
    {
        return [
            'name' => $this->string('name')->toString(),
            'unit_price' => $this->integer('unit_price'),
            'tax_category' => $this->enum('tax_category', TaxCategory::class) ?? TaxCategory::Reduced,
            'sort_order' => $this->integer('sort_order'),
            'is_daily' => $this->boolean('is_daily'),
        ];
    }

    /**
     * 品名の前後の空白を落とす。値段と並び順は全角の数字と桁の区切り（, ，）を直してから見る。
     * 税の区分と日替わりの枠の印の既定は足すときだけ入れる（直すときに入れると、標準税率の品目が黙って軽減税率になり、
     * 枠が黙って外れる）。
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

        if ($this->route('menuItem') === null && ! $this->has('tax_category')) {
            $merge['tax_category'] = TaxCategory::Reduced->value;
        }

        if ($this->route('menuItem') === null && $this->input('is_daily') === null) {
            $merge['is_daily'] = '0';
        }

        $this->merge($merge);
    }

    /**
     * 全角の数字を半角にし、前後の空白を落とす。桁の区切りは 3 桁ごとの形（1,200・1,000,000）のときだけ落とす。
     * それ以外の位置の区切り（1,2,3 など）は残して、数字の検査で断る。
     */
    private static function digits(string $value): string
    {
        $value = str_replace('，', ',', mb_convert_kana(JpText::trim($value), 'n', 'UTF-8'));

        return preg_match('/\A[1-9][0-9]{0,2}(,[0-9]{3})+\z/', $value) === 1 ? str_replace(',', '', $value) : $value;
    }
}
