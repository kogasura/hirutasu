<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Domain\Geo\Prefecture;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Kitchen\KitchenReadiness;
use App\Domain\Kitchen\KitchenReadinessInput;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Kitchen\ReadinessItem;
use App\Domain\Text\JpText;
use App\Support\Kitchen\KitchenContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * お店の情報の入力（設計書 §6-2 K-3・K-9）。店の id は受けない（店はログインのアカウントで決まる）。
 * 1 行の欄は、前後の空白を JpText::trim で落としてから確かめる。紹介文は行頭の字下げを残し、
 * 前後の改行と行末の空白だけを落とす。任意の欄は空なら null にする。
 * 正しくない UTF-8 は落とさずにそのまま確かめ、「<欄>に使えない字が入っています」で断る（黙って空にしない）。
 * 長さは kitchens の列に収まる形にする。店の名前は、はじめの情報と同じ 50 字まで。
 * 電話は、お店を始めた後（DRAFT でない店）は必須（ユーザーの決定 2026-11-30）。店の状態は店の文脈（KitchenContext）から読む。
 */
final class ShopRequest extends FormRequest
{
    /** 店の名前の長さ（はじめの情報と同じ） */
    private const int NAME_MAX = 50;

    /** 紹介文の長さ（kitchens.intro の TEXT のバイト数） */
    private const int INTRO_MAX_BYTES = 65535;

    /**
     * 1 行の欄で断る字。改行と制御文字（行と段落の区切りの字も改行とみなす）と、字の向きを変える字。
     * 絵文字をつなぐ ZWJ（U+200D）は通す（ユーザーの決定 2026-11-30）。
     */
    private const string NO_CONTROL = '/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** 紹介文で断る字。1 行の欄と同じ字から、改行（LF）だけを外す。 */
    private const string NO_CONTROL_BUT_LF = '/[^\P{Cc}\n]|[\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** 紹介文の行末で落とす字。JpText::trim の字から改行（LF）だけを外す。 */
    private const string LINE_END_SPACE = '[\x{0}-\x{9}\x{B}-\x{1F}\x{7F}-\x{9F}\p{Z}\p{Cf}]';

    /** 1 行の任意の欄（キー => 列の長さ） */
    private const array LINE_FIELDS = [
        'address' => 255,
        'hours' => 100,
        'closed_days_text' => 100,
    ];

    /** 欄の名前（断る文に使う） */
    private const array LABELS = [
        'name' => '店の名前',
        'notify_email' => '発注の知らせの宛先',
        'prefecture' => '都道府県',
        'address' => '所在地',
        'phone' => '電話',
        'hours' => '営業時間',
        'closed_days_text' => '定休日',
        'intro' => '紹介文',
        'business_weekdays' => '営業する曜日',
    ];

    /** 電話の形が違うときの字 */
    private const string PHONE_MESSAGE = '電話の番号を、市外局番から入れてください';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', self::utf8Rule('name'), 'max:'.self::NAME_MAX, 'not_regex:'.self::NO_CONTROL],
            // ASCII の字だけ。254 字は kitchens.notify_email の長さ
            'notify_email' => ['required', 'string', self::utf8Rule('notify_email'), 'max:254', 'regex:/\A[\x21-\x7E]+\z/', 'email:filter'],
            // JIS のコード（1〜47）。in は字にして厳密に比べるので、01・20.0・配列は通らない
            'prefecture' => ['nullable', Rule::in(Prefecture::codes())],
            // 20 字は kitchens.phone の長さ。お店を始めた後は必須。状態は確かめるときに文脈の店から読む
            'phone' => ['nullable', Rule::requiredIf(fn (): bool => $this->kitchenStarted()), 'string', self::utf8Rule('phone'), 'max:20', self::phoneRule()],
            'intro' => ['nullable', 'string', self::utf8Rule('intro'), 'not_regex:'.self::NO_CONTROL_BUT_LF, self::introLengthRule()],
            // 営業する曜日は ISO の番号（月＝1〜日＝7）。1 つも選ばなければ送られない（どの曜日も休み）
            'business_weekdays' => ['nullable', 'array', 'max:7'],
            'business_weekdays.*' => ['required', 'regex:/\A[1-7]\z/'],
        ];

        foreach (self::LINE_FIELDS as $key => $max) {
            $rules[$key] = ['nullable', 'string', self::utf8Rule($key), 'max:'.$max, 'not_regex:'.self::NO_CONTROL];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        // 字は「属性.規則」のキーで決める。属性だけのキーは、UTF-8 の確かめ（closure）の字まで上書きするので使わない
        $messages = [
            'name.required' => '店の名前を入れてください',
            'name.max' => '店の名前は '.self::NAME_MAX.' 字までにしてください',
            'notify_email.required' => '宛先のメールを入れてください',
            'notify_email.string' => '宛先のメールの形が違います',
            'notify_email.max' => '宛先のメールの形が違います',
            'notify_email.regex' => '宛先のメールの形が違います',
            'notify_email.email' => '宛先のメールの形が違います',
            'prefecture' => '都道府県を選んでください',
            'phone.required' => '電話を入れてください',
            'phone.string' => self::PHONE_MESSAGE,
            'phone.max' => self::PHONE_MESSAGE,
            'business_weekdays' => '営業する曜日を選んでください',
            'business_weekdays.*' => '営業する曜日を選んでください',
        ];

        foreach (self::LINE_FIELDS as $key => $max) {
            $messages[$key.'.max'] = self::LABELS[$key].'は '.$max.' 字までにしてください';
        }

        foreach (['name', 'intro', ...array_keys(self::LINE_FIELDS)] as $key) {
            $messages[$key.'.not_regex'] = self::LABELS[$key].'に使えない字が入っています';
            $messages[$key.'.string'] = self::LABELS[$key].'に使えない字が入っています';
        }

        return $messages;
    }

    /**
     * 確かめた後の値（前後の空白を落とし、空を null にした物）。確かめた後だけ呼ぶ。
     *
     * @return array{name: string, notify_email: string, prefecture: int|null, address: string|null, phone: string|null, hours: string|null, closed_days_text: string|null, intro: string|null, business_weekdays: int}
     */
    public function profile(): array
    {
        /** @var array<string> $days 値は検証で 1〜7 の数字の字だけになっている */
        $days = (array) $this->input('business_weekdays', []);
        $isoDays = array_values(array_map(intval(...), $days));

        return [
            'name' => $this->string('name')->toString(),
            'notify_email' => $this->string('notify_email')->toString(),
            'prefecture' => $this->filled('prefecture') ? $this->integer('prefecture') : null,
            'address' => $this->optional('address'),
            'phone' => $this->optional('phone'),
            'hours' => $this->optional('hours'),
            'closed_days_text' => $this->optional('closed_days_text'),
            'intro' => $this->optional('intro'),
            'business_weekdays' => BusinessWeekdays::fromIsoDays($isoDays)->toBits(),
        ];
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        // 正しくない UTF-8 は触らずに残す（JpText::trim は空にしてしまう）。規則の側で断る
        foreach (['name', 'notify_email', 'prefecture', 'phone', ...array_keys(self::LINE_FIELDS)] as $key) {
            $value = $this->input($key);

            if (is_string($value) && mb_check_encoding($value, 'UTF-8')) {
                $merge[$key] = self::emptyToNull(JpText::trim($value));
            }
        }

        // 紹介文は改行と行頭の字下げを残す。CRLF と CR は LF にそろえる
        $intro = $this->input('intro');
        if (is_string($intro) && mb_check_encoding($intro, 'UTF-8')) {
            $merge['intro'] = self::emptyToNull(self::trimMultiline(str_replace(["\r\n", "\r"], "\n", $intro)));
        }

        $this->merge($merge);
    }

    /**
     * 文脈の店が、お店を始めた後か（DRAFT でない）。店の id は入力から受けない。
     */
    private function kitchenStarted(): bool
    {
        return $this->container->make(KitchenContext::class)->kitchen()->status !== KitchenStatus::Draft;
    }

    private function optional(string $key): ?string
    {
        $value = $this->input($key);

        return is_string($value) ? $value : null;
    }

    private static function emptyToNull(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    /**
     * 複数行の字の、各行の行末の空白と、前後の改行を落とす。行頭の空白（字下げ）は残す。
     * 空白の続きの頭からだけ合わせて、長い空白でも時間が延びないようにする。値は正しい UTF-8 で、LF にそろえた物。
     */
    private static function trimMultiline(string $value): string
    {
        $space = self::LINE_END_SPACE;
        $trimmed = preg_replace('/(?<!'.$space.')'.$space.'++$/um', '', $value) ?? $value;

        return trim($trimmed, "\n");
    }

    /**
     * 正しい UTF-8 か。違えば「<欄>に使えない字が入っています」で断る。
     */
    private static function utf8Rule(string $key): Closure
    {
        $message = self::LABELS[$key].'に使えない字が入っています';

        return static function (string $attribute, mixed $value, Closure $fail) use ($message): void {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $fail($message);
            }
        };
    }

    /**
     * 紹介文が kitchens.intro（TEXT）に収まるか。バイトで数える。
     */
    private static function introLengthRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strlen($value) > self::INTRO_MAX_BYTES) {
                $fail('紹介文が長すぎます');
            }
        };
    }

    /**
     * 電話の形は「お店を始める」の判定（KitchenReadiness）と同じ物にする。0 で始まる 10〜11 桁。
     */
    private static function phoneRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            $result = (new KitchenReadiness)->check(new KitchenReadinessInput(
                name: '-',
                notifyEmail: 'phone-check@example.com',
                phone: $value,
                menuItemCount: 1,
            ));

            if (in_array(ReadinessItem::Phone, $result->missing, true)) {
                $fail(self::PHONE_MESSAGE);
            }
        };
    }
}
