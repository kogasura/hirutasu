<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Domain\Text\JpText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * パスワードの再設定のメールを頼む入力（設計書 §11-4 の 7）。
 * 見るのはメールの形だけ。メールの有無は返事に出さない。
 */
final class ForgotRequest extends FormRequest
{
    /** 誤りのときに戻す画面 */
    protected $redirectRoute = 'public.kitchen.forgot';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        // ASCII の見える字だけ（全角の @ や日本語のドメインは断る）。254 字は表の列の長さ
        return [
            'email' => ['required', 'string', 'max:254', 'regex:/\A[\x21-\x7E]+\z/', 'email'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'メールを入れてください',
            'email.*' => 'メールの形が違います。@ のあとまで入れてください',
        ];
    }

    public function email(): string
    {
        return $this->string('email')->toString();
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => JpText::trim($email)]);
        }
    }
}
