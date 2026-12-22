<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\OperatorLoginVersion;
use App\Models\Operator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 運営者の組の route で、セッションのログインの版を照らす（設計書 §11-5・App\Auth\OperatorLoginVersion）。
 * auth:operator の後、route のモデルの解決（SubstituteBindings）の前に動く（bootstrap/app.php の優先の並び）。
 * 版が今と違うとき（止めた後に戻した・パスワードを決め直した）は、ログアウトして /ops/login へ戻す。
 * 止めている間の人は、provider が引かないので auth:operator が先に断る。
 */
final class EnsureOperatorLoginVersion
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $operator = Auth::guard('operator')->user();

        if (! $operator instanceof Operator || ! OperatorLoginVersion::holds($request->session(), $operator)) {
            // この端末だけを切る（オーナーの SetKitchenContext と同じ）
            Auth::guard('operator')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('public.ops.login');
        }

        return $next($request);
    }
}
