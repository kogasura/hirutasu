<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\SearchIndexing;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 全部の返事に、守りのヘッダを付ける（404・500 のエラー画面も含む）。
 * 返事がもう持っているヘッダは上書きしない。ただし Cache-Control は下の決まりで決める。
 */
final class SecurityHeaders
{
    /**
     * 返事が持っていなければ付けるヘッダ。
     * CSP: 読むのは自分の所の物だけ。インラインの script と style 属性は動かさない（Alpine は CSP 版）。
     * form の送り先は自分の所と Stripe の決済画面だけ（決済へは 303 で移る。ブラウザによっては form-action が移った先にも効く）。
     *
     * @var array<string, string>
     */
    private const array HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'same-origin',
        'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
            ."font-src 'self'; connect-src 'self'; form-action 'self' https://checkout.stripe.com; "
            ."frame-ancestors 'none'; base-uri 'self'; object-src 'none'",
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
    ];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        // 検索に載せない印。付けるかは SearchIndexing が決める（<meta> の noindex と同じ判定）
        if (SearchIndexing::noindex($request, $response->getStatusCode()) && ! $response->headers->has('X-Robots-Tag')) {
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        // HTTPS の要求にだけ付ける。includeSubDomains は付けない。
        if ($request->isSecure() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        // 自分で public を付けた返事（写真の配信など）だけを残す。ほかは残させない。
        if (! $response->headers->hasCacheControlDirective('public')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        // ロリポップは expose_php=1 で、php.ini を変えられない。PHP が付ける分も消す。
        $response->headers->remove('X-Powered-By');

        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        return $response;
    }
}
