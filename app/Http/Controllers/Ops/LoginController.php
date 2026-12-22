<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Auth\LoginGuard;
use App\Http\Controllers\Auth\LoginFlow;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\LoginRequest;
use App\Models\Operator;
use App\Services\Auth\LoginCodes;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 運営者のログインとログアウト（設計書 §11-5・§11-4 の 9）。
 * 「ログインしたまま」は使わない（remember は常に false）。
 * 止めた人は provider が引かない。招待しただけ（password_set_at が null）の人も入れない。
 * パスワードが合っても、知らない端末ならメールの確認コードを聞く（D-102・§11-5 の 8・App\Http\Controllers\Auth\LoginFlow）。
 */
final class LoginController extends Controller
{
    public function create(Request $request, LoginCodes $codes): View|RedirectResponse
    {
        // パスワードが合って、コードを待っているなら、コードの画面へ（ログインしていても画面を出す形は変えない）
        if ($codes->hasPending($request->session(), LoginGuard::Operator)) {
            return redirect()->route(LoginGuard::Operator->codeRoute());
        }

        return view('ops.login');
    }

    public function store(LoginRequest $request, LoginFlow $flow, LoginCodes $codes): RedirectResponse
    {
        $operator = $flow->check(LoginGuard::Operator, [
            'email' => $request->email(),
            'password' => $request->password(),
            /** @param Builder<Operator> $query */
            static fn (Builder $query): Builder => $query->whereNotNull('password_set_at'),
        ]);

        if ($operator === null) {
            // 入り直す人の前の待ちは捨てる（ログインの画面に断りを出すため）
            $codes->cancel($request->session(), LoginGuard::Operator);

            // メールが無いのか、パスワードが違うのか、入れない人なのかを分けない
            return redirect()->route('public.ops.login')
                ->withErrors(['email' => LoginRequest::FAILED])
                ->withInput(['email' => $request->email()]);
        }

        return $flow->afterPassword($request, $operator, $request->email());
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
