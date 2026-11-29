<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;

/**
 * メールのリンク（token と email）を確かめる（招待・再設定・設計書 §11-5 の 3・4）。
 * 通らなければ、リンクを開いた画面（前の GET）に戻し、「このリンクは使えません」を出す。
 * リンクの画面（ops.welcome・ops.reset）の 3 つの形もここで決める。
 */
class LinkCheckRequest extends FormRequest
{
    use NormalizesEmail;

    /** ボタンだけ（開いただけでは token を使わない） */
    public const string STATE_BUTTON = 'button';

    /** パスワードを入れる欄 */
    public const string STATE_FORM = 'form';

    /** このリンクは使えない（token が違う・期限が切れた・止めてある・もう使った） */
    public const string STATE_INVALID = 'invalid';

    /** リンクが使えないときの文。どれに当たったかを分けない */
    public const string INVALID = 'このリンクは使えません。';

    /**
     * リンクを開いた画面（GET）の形。token と email は URL の query から取る。
     * 送った後に戻されたとき（検証の誤り）は、誤りの項目で形を決める。
     *
     * @return array{token: string, email: string, state: string}
     */
    public static function pageState(Request $request): array
    {
        $token = $request->query('token');
        $email = $request->query('email');

        if (! is_string($token) || $token === '' || ! is_string($email) || $email === '') {
            return ['token' => '', 'email' => '', 'state' => self::STATE_INVALID];
        }

        $errors = $request->session()->get('errors');
        $bag = $errors instanceof ViewErrorBag ? $errors->getBag('default') : null;

        $state = match (true) {
            $bag?->has('token') === true, $bag?->has('email') === true => self::STATE_INVALID,
            $bag?->has('password') === true => self::STATE_FORM,
            default => self::STATE_BUTTON,
        };

        return ['token' => $token, 'email' => $email, 'state' => $state];
    }

    /**
     * パスワードを決めた後、ログインの画面に出す知らせ（<x-action-form notice="login">）。
     *
     * @return array{for: string, text: string, undo: null, tone: string}
     */
    public static function doneNotice(): array
    {
        return ['for' => 'login', 'text' => 'パスワードを決めました', 'undo' => null, 'tone' => 'ok'];
    }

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
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'max:254'],
        ];
    }

    /** 検証を通った token */
    public function token(): string
    {
        return $this->string('token')->toString();
    }
}
