<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

/**
 * メールのリンクからパスワードを決める（招待・再設定・設計書 §11-5 の 3・4）。
 * 通らなければ、リンクを開いた画面（GET）に戻す（戻り先は LinkCheckRequest が route で決める）。
 * パスワードの誤りなら、入れる欄を出し直す。
 */
final class SetPasswordRequest extends LinkCheckRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            // bcrypt は 72 byte より後ろを見ない
            'password' => ['required', 'string', 'min:8', 'max:72'],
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
            'password.min' => '短すぎます。8 文字以上にしてください。',
            'password.max' => '長すぎます。72 文字までにしてください。',
        ];
    }

    /** 検証を通ったパスワード */
    public function password(): string
    {
        return $this->string('password')->toString();
    }
}
