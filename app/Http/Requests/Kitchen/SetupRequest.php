<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Domain\Kitchen\KitchenReadiness;
use App\Domain\Kitchen\KitchenReadinessInput;
use App\Domain\Kitchen\ReadinessItem;
use App\Domain\Text\JpText;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * はじめの情報の入力（設計書 §13-2・K-4）。店の id は受けない（店はログインのアカウントで決まる）。
 * 前後の空白は JpText::trim で落としてから確かめる。
 */
final class SetupRequest extends FormRequest
{
    /** 店の名前とオーナーの氏名の長さ */
    private const int NAME_MAX = 50;

    /** 改行と制御文字（行と段落の区切りの字も改行とみなす） */
    private const string NO_CONTROL = '/[\p{Cc}\p{Zl}\p{Zp}]/u';

    /** 落とす前後の空白を見る項目 */
    private const array TRIMMED = ['name', 'notify_email', 'owner_name', 'owner_phone'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string|ValidationRule|Closure>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.self::NAME_MAX, 'not_regex:'.self::NO_CONTROL],
            // ASCII の字だけ。254 字は kitchens.notify_email の長さ
            'notify_email' => ['required', 'string', 'max:254', 'regex:/\A[\x21-\x7E]+\z/', 'email:filter'],
            'owner_name' => ['required', 'string', 'max:'.self::NAME_MAX, 'not_regex:'.self::NO_CONTROL],
            'owner_phone' => ['required', 'string', self::phoneRule()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $email = '宛先のメールの形が違います';
        $phone = '電話の番号を、市外局番から入れてください';

        return [
            'name.required' => '店の名前を入れてください',
            'name.string' => '店の名前を入れてください',
            'name.max' => '店の名前は 50 字までにしてください',
            'name.not_regex' => '店の名前に改行は入れられません',
            'notify_email.required' => '宛先のメールを入れてください',
            'notify_email.string' => $email,
            'notify_email.max' => $email,
            'notify_email.regex' => $email,
            'notify_email.email' => $email,
            'owner_name.required' => 'お名前を入れてください',
            'owner_name.string' => 'お名前を入れてください',
            'owner_name.max' => 'お名前は 50 字までにしてください',
            'owner_name.not_regex' => 'お名前に改行は入れられません',
            'owner_phone.required' => $phone,
            'owner_phone.string' => $phone,
        ];
    }

    /**
     * 確かめた後の値（前後の空白を落とした物）。確かめた後だけ呼ぶ。
     */
    public function shopName(): string
    {
        return $this->string('name')->toString();
    }

    public function notifyEmail(): string
    {
        return $this->string('notify_email')->toString();
    }

    public function ownerName(): string
    {
        return $this->string('owner_name')->toString();
    }

    public function ownerPhone(): string
    {
        return $this->string('owner_phone')->toString();
    }

    protected function prepareForValidation(): void
    {
        $trimmed = [];

        foreach (self::TRIMMED as $key) {
            $value = $this->input($key);

            if (is_string($value)) {
                $trimmed[$key] = JpText::trim($value);
            }
        }

        $this->merge($trimmed);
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
                $fail('電話の番号を、市外局番から入れてください');
            }
        };
    }
}
