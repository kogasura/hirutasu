<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use App\Domain\Geo\Prefecture;
use App\Domain\Text\JpText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 現場を作る・直すときの入力（設計書 §6-1 O-1・O-5・§10-3）。
 * 長さは sites の列に合わせる。申し送りは Atlas と同じ 1,000 字まで。加算額は 0〜10,000 円の整数。
 */
final class SiteRequest extends FormRequest
{
    /** 字の項目。前後の空白を JpText::trim で落とす */
    private const array TEXT_FIELDS = ['name', 'address', 'delivery_note', 'markup', 'prefecture'];

    /** 運営者の組の route だけで使う（ログインは auth:operator が見る） */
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
            'name' => ['required', 'string', 'max:100'],
            'prefecture' => ['required', 'integer', Rule::in(Prefecture::codes())],
            'address' => ['required', 'string', 'max:255'],
            'delivery_note' => ['nullable', 'string', 'max:1000'],
            'markup' => ['required', 'integer', 'between:0,10000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => '現場名を入れてください',
            'name.string' => '現場名を入れてください',
            'name.max' => '現場名は 100 字までにしてください',
            'prefecture.required' => '都道府県を選んでください',
            'prefecture.integer' => '都道府県を選んでください',
            'prefecture.in' => '都道府県を選んでください',
            'address.required' => '住所を入れてください',
            'address.string' => '住所を入れてください',
            'address.max' => '住所は 255 字までにしてください',
            'delivery_note.string' => '申し送りを字で入れてください',
            'delivery_note.max' => '申し送りは 1,000 字までにしてください',
            'markup.required' => '加算額を入れてください',
            'markup.integer' => '加算額を数字で入れてください',
            'markup.between' => '加算額は 0〜10,000 円にしてください',
        ];
    }

    /**
     * 検証の前に、字の前後の空白を落とす。何も残らなければ空（null）にする。
     */
    protected function prepareForValidation(): void
    {
        $trimmed = [];

        foreach (self::TEXT_FIELDS as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $value = JpText::trim($value);
                $trimmed[$field] = $value === '' ? null : $value;
            }
        }

        $this->merge($trimmed);
    }

    /**
     * 検証を通った値を、sites の列の形にして返す。
     *
     * @return array{name: string, prefecture: int, address: string, delivery_note: string|null, markup: int}
     */
    public function siteData(): array
    {
        $name = $this->validated('name');
        $prefecture = $this->validated('prefecture');
        $address = $this->validated('address');
        $note = $this->validated('delivery_note');
        $markup = $this->validated('markup');

        return [
            'name' => is_string($name) ? $name : '',
            'prefecture' => is_numeric($prefecture) ? (int) $prefecture : 0,
            'address' => is_string($address) ? $address : '',
            'delivery_note' => is_string($note) ? $note : null,
            'markup' => is_numeric($markup) ? (int) $markup : 0,
        ];
    }
}
