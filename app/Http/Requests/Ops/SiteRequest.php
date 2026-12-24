<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use App\Domain\Geo\Prefecture;
use App\Domain\Text\JpText;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 現場を作る・直すときの入力（設計書 §6-1 O-1・O-5・§10-3）。
 * 長さは sites の列に合わせる。申し送りは Atlas と同じ 1,000 字まで。加算額は 0〜10,000 円の整数。
 * キャンペーンの表示（D-114）は、チェック（campaign_on）と終わりの日（campaign_ends_on・空でよい）。
 * 現場名は 1 行の名前なので、制御文字・改行・向きを変える字を断る（ZWJ は通す）。
 * 申し送りの正しくない UTF-8 は落とさずにそのまま確かめ、「備考に使えない字が入っています」で断る（黙って空にしない）。
 */
final class SiteRequest extends FormRequest
{
    /** 前後の空白を JpText::trim で落とす項目（数の項目も入力は字で来るので含める） */
    private const array TRIMMED_FIELDS = ['name', 'address', 'delivery_note', 'markup', 'prefecture'];

    /** 申し送りに正しくない UTF-8 があるときの字 */
    private const string DELIVERY_NOTE_INVALID = '備考に使えない字が入っています';

    /** 1 行の名前で断る字（制御文字・行と段の区切り・向きを変える字） */
    private const string FORBIDDEN_IN_NAME = '/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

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
            'name' => ['required', 'string', 'max:100', 'not_regex:'.self::FORBIDDEN_IN_NAME],
            // numeric を先に置く。true は integer と in を通ってしまうが、numeric で断れる
            'prefecture' => ['required', 'numeric', 'integer', Rule::in(Prefecture::codes())],
            'address' => ['required', 'string', 'max:255'],
            'delivery_note' => ['nullable', 'string', self::utf8Rule(), 'max:1000'],
            'markup' => ['required', 'numeric', 'integer', 'between:0,10000'],
            'campaign_on' => ['nullable', 'in:1'],
            'campaign_ends_on' => ['nullable', 'string', 'date_format:Y-m-d'],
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
            'name.not_regex' => '現場名に使えない字が入っています',
            'prefecture.required' => '都道府県を選んでください',
            'prefecture.numeric' => '都道府県を選んでください',
            'prefecture.integer' => '都道府県を選んでください',
            'prefecture.in' => '都道府県を選んでください',
            'address.required' => '住所を入れてください',
            'address.string' => '住所を入れてください',
            'address.max' => '住所は 255 字までにしてください',
            'delivery_note.string' => '備考を字で入れてください',
            'delivery_note.max' => '備考は 1,000 字までにしてください',
            'markup.required' => '加算額を入れてください',
            'markup.numeric' => '加算額は 0〜10,000 円の整数で入れてください',
            'markup.integer' => '加算額は 0〜10,000 円の整数で入れてください',
            'markup.between' => '加算額は 0〜10,000 円の整数で入れてください',
            'campaign_on.in' => 'キャンペーンの表示を選び直してください',
            'campaign_ends_on.string' => '終わりの日を選び直してください',
            'campaign_ends_on.date_format' => '終わりの日を選び直してください',
        ];
    }

    /**
     * 検証の前に、字の前後の空白を落とす。何も残らなければ空（null）にする。
     * 加算額は、日本語のキーボードで打った全角の数字を半角にする。
     */
    protected function prepareForValidation(): void
    {
        $trimmed = [];

        foreach (self::TRIMMED_FIELDS as $field) {
            $value = $this->input($field);

            // 申し送りの正しくない UTF-8 は触らずに残す（JpText::trim は空にしてしまう）。規則の側で断る
            if ($field === 'delivery_note' && is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                continue;
            }

            if (is_string($value)) {
                $value = JpText::trim($value);

                if ($field === 'markup') {
                    $value = mb_convert_kana($value, 'n', 'UTF-8');
                }

                $trimmed[$field] = $value === '' ? null : $value;
            }
        }

        $this->merge($trimmed);
    }

    /**
     * 検証を通った値を、sites の列の形にして返す。
     *
     * @return array{name: string, prefecture: int, address: string, delivery_note: string|null, markup: int, campaign_on: bool, campaign_ends_on: string|null}
     */
    public function siteData(): array
    {
        return [
            'name' => $this->string('name')->toString(),
            'prefecture' => $this->integer('prefecture'),
            'address' => $this->string('address')->toString(),
            'delivery_note' => $this->filled('delivery_note') ? $this->string('delivery_note')->toString() : null,
            'markup' => $this->integer('markup'),
            'campaign_on' => $this->input('campaign_on') === '1',
            'campaign_ends_on' => $this->filled('campaign_ends_on') ? $this->string('campaign_ends_on')->toString() : null,
        ];
    }

    /**
     * 申し送りが正しい UTF-8 か。違えば「備考に使えない字が入っています」で断る。
     */
    private static function utf8Rule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $fail(self::DELIVERY_NOTE_INVALID);
            }
        };
    }
}
