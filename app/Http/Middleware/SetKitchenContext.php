<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\KitchenLoginVersion;
use App\Models\KitchenAccount;
use App\Support\Kitchen\KitchenContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * オーナーの組の route で、ログインのアカウントから店の文脈を張る（設計書 §11-1・§11-2 の 1）。
 * auth:kitchen の後、route のモデルの解決（SubstituteBindings）の前に動く（bootstrap/app.php の優先の並び）。
 *
 * アカウントを止めた・消した、または店を消したとき、ログインの版が今と違うとき（止めた後に戻した・パスワードを決め直した・O-7）は、
 * ログアウトして /kitchen/login へ戻す。
 * 止められた店（SUSPENDED）は通す（締め切った注文の確認と「届けた」を続けるため・§4-1）。
 * 要求の終わりに文脈を捨てる（同じアプリで次の要求を受けても残さない）。
 * 流す形の返事（CSV など）では、本体の中で店の持ち物を引けない。要るときは先に引いておく。
 */
final class SetKitchenContext
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $account = Auth::guard('kitchen')->user();

        if (! $account instanceof KitchenAccount || ! self::isActive($account)) {
            Auth::guard('kitchen')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('public.kitchen.login');
        }

        // 版が違うときは、この端末だけを切る。logout() は remember_token を作り直し、入り直した別の端末の「ログインしたまま」まで消すため
        if (! KitchenLoginVersion::holds($request->session(), $account)) {
            Auth::guard('kitchen')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('public.kitchen.login');
        }

        app(KitchenContext::class)->set($account);

        try {
            return $next($request);
        } finally {
            app()->forgetInstance(KitchenContext::class);
        }
    }

    /**
     * アカウントを止めていない・消していない、かつ店を消していないか。止められた店（SUSPENDED）は有効とみなす。
     */
    private static function isActive(KitchenAccount $account): bool
    {
        // 消した店は SoftDeletes の scope で引けず null になる。読み込み済みの店は trashed で見る
        $kitchen = $account->kitchen;

        return $account->disabled_at === null
            && ! $account->trashed()
            && $kitchen !== null
            && ! $kitchen->trashed();
    }
}
