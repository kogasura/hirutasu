<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Http\Controllers\Kitchen\WelcomeController;
use App\Services\Kitchen\KitchenOnboarding;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\Rules\Password;

/**
 * 登録の続きの 2 つの POST（設計書 §11-4 の 5・6）。
 * リンクを確かめる POST は token だけ。パスワードを決める POST は token とパスワード（確認つき）。
 * 運営者の招待で同意がまだの token なら、同意のチェックも要る（文は SignupRequest と同じ）。
 * token が送られていないときは、一律の「このリンクは使えません」の画面を返す。
 * パスワードがだめなときは、前の画面に戻さず、同じ token のままパスワードの画面をエラーつきで出す
 * （token を URL やセッションに置かないため、戻る先が無い）。そのとき token が使えなければ、断りの画面を返す。
 */
final class WelcomeRequest extends FormRequest
{
    /** パスワードの短さの下限（字の数） */
    public const int PASSWORD_MIN = 12;

    /** パスワードの長さの上限（バイトの数）。bcrypt は 72 バイトより先を捨てるため */
    public const int PASSWORD_MAX_BYTES = 72;

    /** パスワードを決める route の名前 */
    private const string PASSWORD_ROUTE = 'public.kitchen.welcome.password';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string|Password|Closure>>
     */
    public function rules(): array
    {
        $rules = [
            'token' => ['required', 'string', 'max:255'],
        ];

        if ($this->routeIs(self::PASSWORD_ROUTE)) {
            // 制御文字（NUL など）はハッシュを作れないので断る
            $rules['password'] = [
                'required',
                'string',
                Password::min(self::PASSWORD_MIN),
                self::maxBytes(...),
                'not_regex:/[\x00-\x1F\x7F]/',
                'confirmed',
            ];

            $token = $this->input('token');
            $signup = is_string($token) ? app(KitchenOnboarding::class)->usableSignup($token) : null;

            if ($signup !== null && KitchenOnboarding::needsConsent($signup)) {
                $rules['consent'] = ['accepted'];
            }
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.required' => 'パスワードを入れてください',
            'password.string' => 'パスワードを入れてください',
            'password.min' => '短すぎます。'.self::PASSWORD_MIN.' 文字以上にしてください',
            'password.not_regex' => '使えない字が入っています',
            'password.confirmed' => '2 つのパスワードが合いません',
            'consent.accepted' => '同意のチェックを入れてください',
        ];
    }

    public function signupToken(): string
    {
        return $this->string('token')->toString();
    }

    public function newPassword(): string
    {
        return $this->string('password')->toString();
    }

    protected function failedValidation(Validator $validator): never
    {
        if ($validator->errors()->has('token')) {
            throw new HttpResponseException(WelcomeController::refused());
        }

        // 使えない token には、パスワードのエラーより先に断りの画面を返す
        $signup = app(KitchenOnboarding::class)->usableSignup($this->signupToken());

        if ($signup === null) {
            throw new HttpResponseException(WelcomeController::refused());
        }

        // x-field は共有の $errors から引くので、検証のエラーを共有に置き換える
        view()->share('errors', (new ViewErrorBag)->put('default', $validator->errors()));

        throw new HttpResponseException(WelcomeController::passwordForm($this->signupToken(), $signup, 422));
    }

    /**
     * 72 バイトを超えるパスワードを断る（bcrypt が先を黙って捨てるため）。
     */
    private static function maxBytes(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > self::PASSWORD_MAX_BYTES) {
            $fail('パスワードは 72 バイト以内にしてください');
        }
    }
}
