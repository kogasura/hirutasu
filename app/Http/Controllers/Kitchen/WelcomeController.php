<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Auth\LoginFlow;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\WelcomeRequest;
use App\Mail\Kitchen\RegisteredMail;
use App\Models\KitchenSignup;
use App\Services\Auth\TrustedDevices;
use App\Services\Kitchen\KitchenOnboarding;
use App\Support\Alert;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * 登録の続き・パスワードを決める（設計書 §11-4 の 5・6・9・§13-2）。
 * 使えないリンクには、期限切れか使用済みかを分けずに、同じ「このリンクは使えません」の画面を返す。
 */
final class WelcomeController extends Controller
{
    /** パスワードを決めた後の行き先（はじめの情報）の route */
    private const string SETUP_ROUTE = 'kitchen.setup';

    /** 登録が済んだメールに書く、次から入る所の route */
    private const string LOGIN_ROUTE = 'public.kitchen.login';

    /** 登録が済んだメールに書く、パスワードを忘れたときの route */
    private const string FORGOT_ROUTE = 'public.kitchen.forgot';

    /**
     * メールのリンクを開いた先。token は確かめず、使わない。ボタンで POST に渡すだけ。
     */
    public function show(Request $request): Response
    {
        $token = $request->query('token');

        return response()->view('kitchen.welcome', [
            'token' => is_string($token) ? $token : '',
            'refused' => false,
        ]);
    }

    /**
     * ボタンで token を確かめる。使えるならパスワードの画面を出す（token はまだ使わない）。
     */
    public function check(WelcomeRequest $request, KitchenOnboarding $onboarding): Response
    {
        $token = $request->signupToken();
        $signup = $onboarding->usableSignup($token);

        if ($signup === null) {
            return self::refused();
        }

        return self::passwordForm($token, $signup);
    }

    /**
     * パスワードを決め、店とログインを作ってログインさせる。セッションの id は作り直す。
     * 登録が済んだことと、次から入る所をメールで知らせる。
     * メールのリンクで本人と分かったので、この端末を信じる（次のログインでコードを聞かない・D-105）。
     */
    public function password(WelcomeRequest $request, KitchenOnboarding $onboarding, LoginFlow $flow): Response|RedirectResponse
    {
        $account = $onboarding->complete($request->signupToken(), $request->newPassword(), $request->boolean('consent'));

        if ($account === null) {
            return self::refused();
        }

        // 次から入る所を知らせる（招待のリンクはもう使えない）。店とログインはもうできているので、
        // メールを積めなくても登録は止めない（運営に知らせるだけ）。
        try {
            Mail::to($account->email)->queue(new RegisteredMail(route(self::LOGIN_ROUTE), route(self::FORGOT_ROUTE)));
        } catch (Throwable $e) {
            // 例外の文には SQL や積もうとした中身（宛先）が入ることがあるので、種類だけを書く
            Alert::send('登録が済んだメールを積めませんでした', '店の id: '.$account->kitchen_id.' / '.$e::class);
        }

        // login がセッションの id を作り直す。パスワードでのログインと同じく「ログインしたまま」にする（D-95）
        Auth::guard('kitchen')->login($account, true);

        return $flow->trustDevice(redirect()->route(self::SETUP_ROUTE), $account, TrustedDevices::VIA_SIGNUP);
    }

    /**
     * パスワードを決める画面。検証に落ちたとき（WelcomeRequest）も、ここで作る。
     */
    public static function passwordForm(#[\SensitiveParameter] string $token, KitchenSignup $signup, int $status = 200): Response
    {
        return response()->view('kitchen.welcome-password', [
            'token' => $token,
            'email' => $signup->email,
            'needsConsent' => KitchenOnboarding::needsConsent($signup),
        ], $status);
    }

    /**
     * 一律の「このリンクは使えません」の画面。断りの画面はここだけで作る。
     */
    public static function refused(): Response
    {
        return response()->view('kitchen.welcome', ['refused' => true]);
    }
}
