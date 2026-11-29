<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Domain\Text\JpText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 店のオーナーのログインの入力（設計書 §11-4 の 9）。
 * 形は見ない（違えば入れないだけ）。メールの有無が分かる文を出さない。
 */
final class LoginRequest extends FormRequest
{
    /** 誤りのときに戻す画面 */
    protected $redirectRoute = 'public.kitchen.login';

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
            'email' => ['required', 'string', 'max:254'],
            'password' => ['required', 'string', 'max:255'],
            'remember' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'メールを入れてください',
            'email.*' => 'メールかパスワードが違います',
            'password.required' => 'パスワードを入れてください',
            'password.*' => 'メールかパスワードが違います',
            'remember.*' => 'ログインしたままの選び方が違います',
        ];
    }

    public function email(): string
    {
        return $this->string('email')->toString();
    }

    public function password(): string
    {
        return $this->string('password')->toString();
    }

    public function remember(): bool
    {
        return $this->boolean('remember');
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => JpText::trim($email)]);
        }
    }
}
