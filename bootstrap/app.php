<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureKitchenSelfSignupOpen;
use App\Http\Middleware\EnsureOperatorLoginVersion;
use App\Http\Middleware\FailClosedThrottleRequests;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetKitchenContext;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // 全部の返事（404・500 のエラー画面も）に守りのヘッダを付ける。
        // いちばん外に置く。Host 違いの 400・メンテ中の 503・大きすぎる POST の 413 は、
        // 内側の middleware が返すので、append だとヘッダが付かない。
        $middleware->prepend(SecurityHeaders::class);

        // APP_URL の Host だけを受ける（サブドメインも受けない）。local とテストでは Laravel が効かせない。
        // at を渡さないと subdomains: false が効かず、サブドメインまで受けてしまうので、決まった形を渡す。
        $middleware->trustHosts(
            at: /** @return list<string> */ static function (): array {
                $url = config('app.url');
                $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

                return is_string($host) && $host !== '' ? ['^'.preg_quote($host).'$'] : [];
            },
            subdomains: false,
        );

        // throttle は、回数を数えられないとき 503 で断る形に替える（fail-closed・config/hirutasu.php の rate_limits）。
        // kitchen.context は、オーナーの組の route で店の文脈を張る（設計書 §11-1）。auth:kitchen と組で付ける。
        // kitchen.self_signup は、お店が自分で登録する入口を、閉じているとき 404 にする（D-101・routes/public/kitchen-signup.php）。
        // ops.login_version は、運営者の組の route でログインの版を照らす（設計書 §11-5）。auth:operator と組で付ける。
        // alias は呼ぶたびに前の分を上書きするので、1 回にまとめる。
        $middleware->alias([
            'throttle' => FailClosedThrottleRequests::class,
            'kitchen.context' => SetKitchenContext::class,
            'ops.login_version' => EnsureOperatorLoginVersion::class,
            'kitchen.self_signup' => EnsureKitchenSelfSignupOpen::class,
        ]);

        // 店の文脈は、ログインの確かめ（auth）の後、route のモデルの解決（SubstituteBindings）の前に張る（設計書 §11-2 の 1）。
        // 先に解決すると、文脈が無いまま店の持ち物を引き、KitchenContextMissing で落ちる（別の店の行の id に 404 を返せない）。
        $middleware->appendToPriorityList(AuthenticatesRequests::class, SetKitchenContext::class);

        // 運営者の版の照らしも同じ所に置く（切れたセッションに、route のモデルの有る無しを 404 で教えない）。
        $middleware->appendToPriorityList(AuthenticatesRequests::class, EnsureOperatorLoginVersion::class);

        // 自分で登録する入口を閉じる middleware は、throttle より前に動かす（閉じている間は数えずに 404 を返す・D-101）。
        // 並べ替えの決まりに載せないと、Laravel が throttle（優先の並びにある）を先に回してしまう。
        $middleware->prependToPriorityList(ThrottleRequests::class, EnsureKitchenSelfSignupOpen::class);

        // 紹介文（複数行の欄）は、行頭の全角の空白（字下げ）を残すので、前後を落とす middleware から外す。
        // 前後の改行と行末の空白は FormRequest（Kitchen\ShopRequest）で落とす。
        $middleware->trimStrings(except: ['intro']);

        // ログインしていない人の戻り先。/ops の組は運営者の、ほかは店のオーナーのログインへ。
        $middleware->redirectGuestsTo(
            static fn (Request $request): string => route($request->is('ops', 'ops/*') ? 'public.ops.login' : 'public.kitchen.login'),
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
