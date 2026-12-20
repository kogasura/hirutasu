<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\LoginRequest;
use App\Models\Operator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use LogicException;

/**
 * 運営者のログインとログアウト（設計書 §11-5・§11-4 の 9）。
 * 「ログインしたまま」は使わない（remember は常に false）。
 * 止めた人は provider が引かない。招待しただけ（password_set_at が null）の人も入れない。
 */
final class LoginController extends Controller
{
    /** ログインした後の行き先（現場の一覧・admin-design L-4）の route */
    private const string HOME_ROUTE = 'ops.sites.index';

    public function create(): View
    {
        return view('ops.login');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $guard = self::guard();

        $signedIn = $guard->attempt([
            'email' => $request->email(),
            'password' => $request->password(),
            /** @param Builder<Operator> $query */
            static fn (Builder $query): Builder => $query->whereNotNull('password_set_at'),
        ], false);

        if (! $signedIn) {
            // メールが無いのか、パスワードが違うのか、入れない人なのかを分けない
            return redirect()->route('public.ops.login')
                ->withErrors(['email' => LoginRequest::FAILED])
                ->withInput(['email' => $request->email()]);
        }

        // セッションを作り直す（前のセッションの id を使わせない）
        $request->session()->regenerate();

        $operator = $guard->user();

        if (! $operator instanceof Operator) {
            throw new LogicException('ログインした運営者を引けません。');
        }

        $operator->forceFill(['last_login_at' => CarbonImmutable::now('UTC')]);
        $operator->save();

        return redirect()->route(self::HOME_ROUTE);
    }

    public function destroy(Request $request): RedirectResponse
    {
        self::guard()->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('public.ops.login');
    }

    private static function guard(): StatefulGuard
    {
        return auth('operator');
    }
}
