<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use Illuminate\Foundation\Http\FormRequest;

/**
 * パスワードを決め直す入力（設計書 §11-4 の 7）。受けるのはパスワードだけ。
 * token とメールは、リンクを確かめたときに session へ置いた物を使う（PasswordResetController）。
 */
final class ResetRequest extends FormRequest
{
    /** 誤りのときに戻す画面（パスワードの画面） */
    protected $redirectRoute = 'public.kitchen.reset';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        // bcrypt は 72 バイトの先を見ないので、それより長いものは断る
        return [
            'password' => ['required', 'string', 'min:8', 'max:72'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.required' => 'パスワードを入れてください',
            'password.min' => '短すぎます。8 文字以上にしてください',
            'password.max' => '長すぎます。72 文字までにしてください',
            'password.*' => 'パスワードの形が違います',
        ];
    }

    public function password(): string
    {
        return $this->string('password')->toString();
    }
}
