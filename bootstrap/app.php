<?php

declare(strict_types=1);

use App\Http\Middleware\FailClosedThrottleRequests;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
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
        $middleware->alias(['throttle' => FailClosedThrottleRequests::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
