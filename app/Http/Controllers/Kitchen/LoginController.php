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
 */
final class LoginController extends Controller
{
    /** ログインの後に開く画面。route はまだ無いので字で書く */
    private const string HOME_PATH = '/kitchen';

    /** 入れないときの文 */
    private const string FAILED = 'メールかパスワードが違います';

    public function create(): View|RedirectResponse
    {
        if (Auth::guard('kitchen')->check()) {
            return redirect(self::HOME_PATH);
        }

        return view('kitchen.login');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $guard = Auth::guard('kitchen');

        // attempt は、メールが無いときもパスワードが違うときと同じだけ待つ（本体の Timebox）
        $credentials = ['email' => $request->email(), 'password' => $request->password()];

        if (! $guard->attempt($credentials, $request->remember())) {
            return redirect()->route('public.kitchen.login')
                ->withErrors(['email' => self::FAILED])
                ->withInput($request->only('email', 'remember'));
        }

        // セッションの固定を防ぐ（id を作り直す）
        $request->session()->regenerate();

        $account = $guard->user();

        if (! $account instanceof KitchenAccount) {
            throw new LogicException('kitchen の guard の利用者の形が違います。');
        }

        // 状態の列ではない（StateWrites は要らない）
        $account->forceFill(['last_login_at' => now()])->save();

        return redirect(self::HOME_PATH);
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('kitchen')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('public.kitchen.login');
    }
}
