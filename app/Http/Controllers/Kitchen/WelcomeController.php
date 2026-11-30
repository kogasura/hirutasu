<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\WelcomeRequest;
use App\Services\Kitchen\KitchenOnboarding;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * 登録の続き・パスワードを決める（設計書 §11-4 の 5・6・9・§13-2）。
 * 使えないリンクには、期限切れか使用済みかを分けずに、同じ「このリンクは使えません」の画面を返す。
 */
final class WelcomeController extends Controller
{
    /** パスワードを決めた後の行き先（はじめの情報）。route はまだ無いので字で書く */
    private const string SETUP_PATH = '/kitchen/setup';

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
        $email = $onboarding->usableEmail($token);

        if ($email === null) {
            return self::refused();
        }

        return response()->view('kitchen.welcome-password', ['token' => $token, 'email' => $email]);
    }

    /**
     * パスワードを決め、店とログインを作ってログインさせる。セッションの id は作り直す。
     */
    public function password(WelcomeRequest $request, KitchenOnboarding $onboarding): Response|RedirectResponse
    {
        $account = $onboarding->complete($request->signupToken(), $request->newPassword());

        if ($account === null) {
            return self::refused();
        }

        // login がセッションの id を作り直す
        Auth::guard('kitchen')->login($account);

        return redirect(self::SETUP_PATH);
    }

    /**
     * 一律の「このリンクは使えません」の画面。断りの画面はここだけで作る。
     */
    public static function refused(): Response
    {
        return response()->view('kitchen.welcome', ['refused' => true]);
    }
}
