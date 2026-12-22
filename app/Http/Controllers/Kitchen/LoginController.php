<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Auth\LoginGuard;
use App\Http\Controllers\Auth\LoginFlow;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\LoginRequest;
use App\Services\Auth\LoginCodes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * 店のオーナーのログインとログアウト（設計書 §11-4 の 9・12・§13-2）。
 * 止めたログイン（disabled_at）と消したログインは、provider（active_eloquent）が引かないので入れない。
 * 入れないときの文は 1 つだけ（メールがあるかを出さない）。
 * いつも「ログインしたまま」で入る（切り替えは出さない・cookie の期限は 1 年・D-95）。
 * パスワードが合っても、知らない端末ならメールの確認コードを聞く（D-105・App\Http\Controllers\Auth\LoginFlow）。
 */
final class LoginController extends Controller
{
    /** ログインの後に開く画面の route */
    private const string HOME_ROUTE = 'kitchen.home';

    public function create(Request $request, LoginCodes $codes): View|RedirectResponse
    {
        if (Auth::guard('kitchen')->check()) {
            return redirect()->route(self::HOME_ROUTE);
        }

        // パスワードが合って、コードを待っているなら、コードの画面へ
        if ($codes->hasPending($request->session(), LoginGuard::Kitchen)) {
            return redirect()->route(LoginGuard::Kitchen->codeRoute());
        }

        return view('kitchen.login');
    }

    public function store(LoginRequest $request, LoginFlow $flow, LoginCodes $codes): RedirectResponse
    {
        $account = $flow->check(LoginGuard::Kitchen, ['email' => $request->email(), 'password' => $request->password()]);

        if ($account === null) {
            // 入り直す人の前の待ちは捨てる（ログインの画面に断りを出すため）
            $codes->cancel($request->session(), LoginGuard::Kitchen);

            return redirect()->route('public.kitchen.login')
                ->withErrors(['email' => LoginRequest::FAILED])
                ->withInput($request->only('email'));
        }

        return $flow->afterPassword($request, $account, $request->email());
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('kitchen')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // 捨てた後の新しいセッションに入れる（ログインの画面の上の知らせ・D-52）
        return redirect()->route('public.kitchen.login')->with('kitchen_login_notice', 'ログアウトしました');
    }
}
