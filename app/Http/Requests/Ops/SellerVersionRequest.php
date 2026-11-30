<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use App\Domain\Kitchen\KitchenReadiness;
use App\Domain\Kitchen\KitchenReadinessInput;
use App\Domain\Kitchen\ReadinessItem;
use App\Domain\Seller\AddressMode;
use App\Domain\Text\JpText;
use App\Domain\Time\JstDate;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 売り手の新しい版の入力（設計書 §6-1 O-12・§10-3 の sellers・D-32）。
 * 長さは sellers の列に合わせる。住所と電話の出し方は AddressMode の値だけ。
 * 使い始める日は今日（JST）か、それより後。登録番号は T と 13 桁の数字か空。
 * 販売を始めた後（hirutasu.launched が true）は、氏名・通知用の住所と電話を必須にする。
 */
final class SellerVersionRequest extends FormRequest
{
    /** 1 行の欄で断る字（制御文字・行と段の区切り・向きを変える字） */
    private const string FORBIDDEN_IN_LINE = '/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** 字を入れる欄の名前（正しくない UTF-8 を「<欄>に使えない字が入っています」で断る） */
    private const array LABELS = [
        'legal_name' => '氏名（戸籍上）',
        'trade_name' => '屋号',
        'supervisor_name' => '運営統括責任者',
        'notice_address' => '通知用の住所',
        'notice_phone' => '通知用の電話',
        'email' => '連絡先のメール',
        'invoice_registration_no' => '登録番号',
    ];

    /** 電話の形が違うときの字 */
    private const string PHONE_MESSAGE = '通知用の電話の番号を、市外局番から入れてください';

    /** 運営者の組の route だけで使う（ログインは auth:operator が見る） */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $launched = config('hirutasu.launched') === true;
        $mustOnLaunch = $launched ? 'required' : 'nullable';
        $today = JstDate::dateOf(CarbonImmutable::now('UTC'));

        return [
            'legal_name' => [$mustOnLaunch, 'bail', 'string', 'encoding:UTF-8', 'max:100', 'not_regex:'.self::FORBIDDEN_IN_LINE],
            'trade_name' => ['required', 'bail', 'string', 'encoding:UTF-8', 'max:100', 'not_regex:'.self::FORBIDDEN_IN_LINE],
            'supervisor_name' => ['nullable', 'bail', 'string', 'encoding:UTF-8', 'max:100', 'not_regex:'.self::FORBIDDEN_IN_LINE],
            'address_mode' => ['required', 'string', Rule::enum(AddressMode::class)],
            'notice_address' => [$mustOnLaunch, 'bail', 'string', 'encoding:UTF-8', 'max:255', 'not_regex:'.self::FORBIDDEN_IN_LINE],
            'notice_phone' => [$mustOnLaunch, 'bail', 'string', 'encoding:UTF-8', 'max:20', self::phoneRule()],
            // ASCII の字だけ。254 字は sellers.email の長さ
            'email' => ['required', 'bail', 'string', 'encoding:UTF-8', 'max:254', 'regex:/\A[\x21-\x7E]+\z/', 'email:filter'],
            'invoice_registration_no' => ['nullable', 'bail', 'string', 'encoding:UTF-8', 'regex:/\AT[0-9]{13}\z/'],
            'valid_from' => ['bail', 'required', 'string', 'date_format:Y-m-d', 'after_or_equal:'.$today],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $encoding = [];
        foreach (self::LABELS as $field => $label) {
            $encoding[$field.'.encoding'] = $label.'に使えない字が入っています';
        }

        // 「属性.規則」のキーが無い規則は、属性だけのキーの字になる
        return [
            ...$encoding,
            'legal_name' => '氏名（戸籍上）を入れてください',
            'legal_name.max' => '氏名（戸籍上）は 100 字までにしてください',
            'legal_name.not_regex' => '氏名（戸籍上）に使えない字が入っています',
            'trade_name' => '屋号を入れてください',
            'trade_name.max' => '屋号は 100 字までにしてください',
            'trade_name.not_regex' => '屋号に使えない字が入っています',
            'supervisor_name' => '運営統括責任者を入れてください',
            'supervisor_name.max' => '運営統括責任者は 100 字までにしてください',
            'supervisor_name.not_regex' => '運営統括責任者に使えない字が入っています',
            'address_mode' => '住所と電話の出し方を選んでください',
            'notice_address' => '通知用の住所を入れてください',
            'notice_address.max' => '通知用の住所は 255 字までにしてください',
            'notice_address.not_regex' => '通知用の住所に使えない字が入っています',
            'notice_phone' => self::PHONE_MESSAGE,
            'notice_phone.required' => '通知用の電話を入れてください',
            'email' => '連絡先のメールの形が違います',
            'email.required' => '連絡先のメールを入れてください',
            'email.max' => '連絡先のメールは 254 字までにしてください',
            'invoice_registration_no' => '登録番号は T と 13 桁の数字で入れてください',
            'valid_from' => '使い始める日を選んでください',
            'valid_from.after_or_equal' => '使い始める日は今日より前にできません',
        ];
    }

    /**
     * 検証の前に、字の前後の空白を落とす。何も残らなければ空（null）にする。
     * 正しくない UTF-8 は触らずに残し、規則の側で断る（JpText::trim は空にしてしまう）。
     */
    protected function prepareForValidation(): void
    {
        $trimmed = [];

        foreach (array_keys($this->rules()) as $field) {
            $value = $this->input($field);

            if (is_string($value) && mb_check_encoding($value, 'UTF-8')) {
                $value = JpText::trim($value);
                $trimmed[$field] = $value === '' ? null : $value;
            }
        }

        $this->merge($trimmed);
    }

    /**
     * 検証を通った値を、sellers の列の形にして返す（stripe_account_id・representative_name・valid_from は入れない）。
     *
     * @return array{legal_name: string|null, trade_name: string, supervisor_name: string|null, address_mode: AddressMode, notice_address: string|null, notice_phone: string|null, email: string, invoice_registration_no: string|null}
     */
    public function sellerData(): array
    {
        return [
            'legal_name' => $this->optional('legal_name'),
            'trade_name' => $this->string('trade_name')->toString(),
            'supervisor_name' => $this->optional('supervisor_name'),
            'address_mode' => AddressMode::from($this->string('address_mode')->toString()),
            'notice_address' => $this->optional('notice_address'),
            'notice_phone' => $this->optional('notice_phone'),
            'email' => $this->string('email')->toString(),
            'invoice_registration_no' => $this->optional('invoice_registration_no'),
        ];
    }

    /** 使い始める日（JST の 'Y-m-d'） */
    public function validFrom(): string
    {
        return $this->string('valid_from')->toString();
    }

    private function optional(string $field): ?string
    {
        return $this->filled($field) ? $this->string($field)->toString() : null;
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

            // 仮の値（店名・宛先・品目の数）は、電話の外の判定を通すため。見るのは電話の判定だけ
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
