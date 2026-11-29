<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Requests\Ops\LinkCheckRequest;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;

/**
 * メールのリンクの画面（ops.welcome・ops.reset）の形を決める（招待・再設定・設計書 §11-5 の 3・4）。
 */
final class LinkPage
{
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
     * ボタン（POST）で確かめた後の画面の形。使えればパスワードの欄、使えなければ「使えません」。
     *
     * @return array{token: string, email: string, state: string}
     */
    public static function checked(LinkCheckRequest $request, bool $valid): array
    {
        return [
            'token' => $request->token(),
            'email' => $request->email(),
            'state' => $valid ? self::STATE_FORM : self::STATE_INVALID,
        ];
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
}
