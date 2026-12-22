<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * お店が自分で登録する入口（/kitchen/signup・/kitchen/signup/sent）を、閉じているときは 404 にする（D-101）。
 * 開くかは config/hirutasu.php の kitchen_self_signup（true のときだけ開く）。route は消さずに残す。
 * 入力の検査と回数の数え（throttle・メールごとの数え）より先に断る（並びは bootstrap/app.php の優先の並び）。
 */
final class EnsureKitchenSelfSignupOpen
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('hirutasu.kitchen_self_signup') === true, 404);

        return $next($request);
    }
}
