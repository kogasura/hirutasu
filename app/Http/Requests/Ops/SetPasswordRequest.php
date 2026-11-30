<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use Closure;
use Illuminate\Validation\Rules\Password;

/**
 * メールのリンクからパスワードを決める（招待・再設定・設計書 §11-5 の 3・4）。
 * 通らなければ、リンクを開いた画面（GET）に戻す（戻り先は LinkCheckRequest が route で決める）。
 * パスワードの誤りなら、入れる欄を出し直す。
 */
final class SetPasswordRequest extends LinkCheckRequest
{
    /** パスワードの短さの下限（字の数） */
    public const int PASSWORD_MIN = 12;

    /** bcrypt が見る長さ（バイト）。日本語は 1 字が 3 バイト */
    private const int PASSWORD_MAX_BYTES = 72;

    /**
     * @return array<string, list<string|Password|Closure>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'password' => [
                'required',
                'string',
                Password::min(self::PASSWORD_MIN),
                // bcrypt は 72 バイトより後ろを見ない。max は字の数で数えるので、バイトで数える
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && strlen($value) > self::PASSWORD_MAX_BYTES) {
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
            'password.required' => 'パスワードを入れてください。',
            'password.string' => 'パスワードを入れてください。',
            'password.min' => '短すぎます。12 文字以上にしてください。',
        ];
    }

    /** 検証を通ったパスワード */
    public function password(): string
    {
        return $this->string('password')->toString();
    }
}
