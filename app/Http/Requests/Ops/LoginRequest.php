<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use App\Auth\LoginGuard;
use App\Services\Auth\LoginCodes;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 運営者のログイン（設計書 §11-5・§11-4 の 9）。
 * 「ログインしたまま」（remember）は受けない。
 */
final class LoginRequest extends FormRequest
{
    use NormalizesEmail;

    /** ログインできないときの文。メールが無いのか、パスワードが違うのかを分けない */
    public const string FAILED = 'メールかパスワードが違います。';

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
            // ASCII の見える字だけ（DB の照合が同じと見る別の字で、回数の数えを避けられないように）
            'email' => ['required', 'string', 'max:254', 'regex:/\A[\x21-\x7E]+\z/'],
            'password' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'メールを入れてください。',
            'password.required' => 'パスワードを入れてください。',
            'email.string' => self::FAILED,
            'email.max' => self::FAILED,
            'email.regex' => self::FAILED,
            'password.string' => self::FAILED,
            'password.max' => self::FAILED,
        ];
    }

    /** 検証を通ったパスワード */
    public function password(): string
    {
        return $this->string('password')->toString();
    }

    /** 前の確認コードの待ちを捨ててから戻す（残すと、ログインの画面がコードの画面へ送り、断りが出ない・LoginController::store と同じ） */
    protected function failedValidation(Validator $validator): void
    {
        app(LoginCodes::class)->cancel($this->session(), LoginGuard::Operator);

        parent::failedValidation($validator);
    }
}
