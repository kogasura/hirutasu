<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\LoginRequest;
use App\Models\KitchenAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use LogicException;

/**
 * 店のオーナーのログインとログアウト（設計書 §11-4 の 9・§13-2）。
 * 止めたログイン（disabled_at）と消したログインは、provider（active_eloquent）が引かないので入れない。
 * 入れないときの文は 1 つだけ（メールがあるかを出さない）。
 * いつも「ログインしたまま」で入る（切り替えは出さない・cookie の期限は 1 年・D-93）。
 */
final class LoginController extends Controller
{
    /** ログインの後に開く画面の route */
    private const string HOME_ROUTE = 'kitchen.home';

    public function create(): View|RedirectResponse
    {
        if (Auth::guard('kitchen')->check()) {
            return redirect()->route(self::HOME_ROUTE);
        }

        return view('kitchen.login');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $guard = Auth::guard('kitchen');

        // attempt は、メールが無いときもパスワードが違うときと同じだけ待つ（本体の Timebox）
        $credentials = ['email' => $request->email(), 'password' => $request->password()];

        if (! $guard->attempt($credentials, true)) {
            return redirect()->route('public.kitchen.login')
                ->withErrors(['email' => LoginRequest::FAILED])
                ->withInput($request->only('email'));
        }

        // セッションの固定を防ぐ（id を作り直す）
        $request->session()->regenerate();

        $account = $guard->user();

        if (! $account instanceof KitchenAccount) {
            throw new LogicException('kitchen の guard の利用者の形が違います。');
        }

        // 状態の列ではない（StateWrites は要らない）
        $account->forceFill(['last_login_at' => now()])->save();

        return redirect()->route(self::HOME_ROUTE);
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
