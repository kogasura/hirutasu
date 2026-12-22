<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Auth\LoginGuard;
use App\Http\Requests\Kitchen\Concerns\TrimsEmail;
use App\Services\Auth\LoginCodes;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 店のオーナーのログインの入力（設計書 §11-4 の 9）。
 * メールは字の種類だけを見る（違えば入れないだけ）。メールの有無が分かる文を出さない。
 * 「ログインしたまま」は選ばせない（いつも維持する・D-95）。
 */
final class LoginRequest extends FormRequest
{
    use TrimsEmail;

    /** 入れないときの文（形の誤りも、パスワード違いも同じ） */
    public const string FAILED = 'メールかパスワードが違います';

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
            'email.required' => 'メールを入れてください',
            'email.*' => self::FAILED,
            'password.required' => 'パスワードを入れてください',
            'password.*' => self::FAILED,
        ];
    }

    public function password(): string
    {
        return $this->string('password')->toString();
    }

    /** 前の確認コードの待ちを捨ててから戻す（残すと、ログインの画面がコードの画面へ送り、断りが出ない・LoginController::store と同じ） */
    protected function failedValidation(Validator $validator): void
    {
        app(LoginCodes::class)->cancel($this->session(), LoginGuard::Kitchen);

        parent::failedValidation($validator);
    }
}
