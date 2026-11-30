<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Domain\Text\JpText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 店の登録の入力（設計書 §11-4 の 1・§6-2 K-1）。受けるのはメールと同意のチェックだけ。
 * メールは前後の空白を落として小文字にそろえてから確かめる。ASCII の字だけを受ける。
 */
final class SignupRequest extends FormRequest
{
    /** kitchen_signups.email の長さ */
    private const int EMAIL_MAX = 254;

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'max:'.self::EMAIL_MAX, 'regex:/\A[\x21-\x7E]+\z/', 'email:filter'],
            'consent' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'メールを入れてください',
            'email.string' => 'メールの形が違います。@ のあとまで入れてください',
            'email.max' => 'メールは '.self::EMAIL_MAX.' 字までにしてください',
            'email.regex' => 'メールは半角の英字・数字・記号で入れてください',
            'email.email' => 'メールの形が違います。@ のあとまで入れてください',
            'consent.accepted' => '同意のチェックを入れてください',
        ];
    }

    /**
     * 確かめた後のメール（小文字にそろえた物）。
     */
    public function email(): string
    {
        return $this->safe()->string('email')->value();
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => strtolower(JpText::trim($email))]);
        }
    }
}
