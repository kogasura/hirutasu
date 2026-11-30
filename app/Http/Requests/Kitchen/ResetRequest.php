<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * パスワードを決め直す入力（設計書 §11-4 の 7）。受けるのはパスワードだけ。
 * token とメールは、リンクを確かめたときに session へ置いた物を使う（PasswordResetController）。
 */
final class ResetRequest extends FormRequest
{
    /** bcrypt が見る長さ（バイト）。日本語は 1 字が 3 バイト */
    private const int MAX_BYTES = 72;

    /** 誤りのときに戻す画面（パスワードの画面） */
    protected $redirectRoute = 'public.kitchen.reset';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string|Closure|Password>>
     */
    public function rules(): array
    {
        // bcrypt は 72 バイトの先を見ないので、それより長いものは断る（max は字の数で数えるので、バイトで数える）
        return [
            'password' => [
                'required',
                'string',
                Password::min(12),
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && strlen($value) > self::MAX_BYTES) {
                        $fail('パスワードは 72 バイト以内にしてください');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.required' => 'パスワードを入れてください',
            'password.min' => '短すぎます。12 文字以上にしてください',
            // 長さの文は rules の closure が出す（'password.*' と書くと、その文を上書きする）
            'password.string' => 'パスワードの形が違います',
        ];
    }

    public function password(): string
    {
        return $this->string('password')->toString();
    }
}
