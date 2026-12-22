<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Auth\LoginGuard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginCodeRequest;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Services\Auth\LoginCodeResult;
use App\Services\Auth\LoginCodes;
use App\Services\Auth\TrustedDevices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * 新しい端末の確認コードの画面と操作（D-105）。店（Kitchen\LoginCodeController）と運営（Ops\LoginCodeController）が継ぐ。
 * どれもログインを見ない公開の route。生きた待ち（パスワードが合った印）が無ければ、ログインの画面へ戻す。
 * 待ちを消した断りはログインの画面、待ちが残る断りはコードの画面に出す（LoginFlow::respond）。
 */
abstract class LoginCodeController extends Controller
{
    abstract protected function guard(): LoginGuard;

    /** コードの画面 */
    abstract protected function page(): View;

    public function show(Request $request, LoginCodes $codes): View|RedirectResponse
    {
        $guard = $this->guard();

        if (Auth::guard($guard->value)->check()) {
            return redirect()->route($guard->homeRoute());
        }

        if (! $codes->hasPending($request->session(), $guard)) {
            $codes->cancel($request->session(), $guard);

            return redirect()->route($guard->loginRoute());
        }

        return $this->page();
    }

    /**
     * コードを比べる。合えば入れて、この端末を信じる。
     */
    public function store(LoginCodeRequest $request, LoginCodes $codes, LoginFlow $flow): RedirectResponse
    {
        $guard = $this->guard();
        $result = $codes->verify($request->session(), $guard, $request->code());

        if ($result instanceof LoginCodeResult) {
            return $flow->respond($request->session(), $guard, $result);
        }

        return $this->signIn($request, $flow, $result);
    }

    /**
     * 同じコードを送り直す。
     */
    public function resend(Request $request, LoginCodes $codes, LoginFlow $flow): RedirectResponse
    {
        $guard = $this->guard();
        $result = $codes->resend($request->session(), $guard);

        return $flow->respond($request->session(), $guard, $result, null, $result === LoginCodeResult::Sent ? 'コードを送り直しました' : null);
    }

    /**
     * 待ちを消して、ログインの画面へ（別のメールで入り直すとき）。
     */
    public function cancel(Request $request, LoginCodes $codes): RedirectResponse
    {
        $guard = $this->guard();
        $codes->cancel($request->session(), $guard);

        return redirect()->route($guard->loginRoute());
    }

    private function signIn(Request $request, LoginFlow $flow, KitchenAccount|Operator $account): RedirectResponse
    {
        return $flow->trustDevice($flow->signIn($request, $account), $account, TrustedDevices::VIA_CODE);
    }
}
