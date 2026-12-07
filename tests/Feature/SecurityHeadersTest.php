<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/**
 * 全部の返事に付ける CSP。インラインの script と style 属性を動かさず、form の送り先は自分と Stripe の決済画面だけ。
 */
const EXPECTED_CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
    ."font-src 'self'; connect-src 'self'; form-action 'self' https://checkout.stripe.com; "
    ."frame-ancestors 'none'; base-uri 'self'; object-src 'none'";

/**
 * 守りのヘッダが付いていることを確かめる（HSTS と Cache-Control は別に見る）。
 */
function assertSecurityHeaders(TestResponse $response): void
{
    $response
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'same-origin')
        ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
        ->assertHeader('Content-Security-Policy', EXPECTED_CSP)
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertHeaderMissing('X-Powered-By');
}

/**
 * 残させない Cache-Control（no-store と private・public は無い）を確かめる。
 */
function assertNoStore(TestResponse $response): void
{
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('public'))->toBeFalse();
}

it('トップの返事に守りのヘッダが付き、残させない', function (): void {
    $response = $this->get('/')->assertStatus(200);

    assertSecurityHeaders($response);
    assertNoStore($response);
});

it('500 の返事にも守りのヘッダが付き、残させない', function (): void {
    Route::get('/__test/boom', function (): never {
        throw new RuntimeException('テストのための失敗です。');
    });

    $response = $this->get('/__test/boom')->assertStatus(500);

    assertSecurityHeaders($response);
    assertNoStore($response);
});

it('自分で public を付けた返事の Cache-Control はそのまま残る', function (): void {
    Route::get('/__test/public', fn () => response('x')
        ->header('Cache-Control', 'public, max-age=31536000, immutable'));

    $response = $this->get('/__test/public')->assertStatus(200);

    expect($response->headers->hasCacheControlDirective('public'))->toBeTrue()
        ->and($response->headers->getCacheControlDirective('max-age'))->toBe('31536000')
        ->and($response->headers->hasCacheControlDirective('immutable'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeFalse()
        ->and($response->headers->hasCacheControlDirective('private'))->toBeFalse();
});

it('https の要求には Strict-Transport-Security が付く', function (): void {
    $this->get('https://localhost/')
        ->assertStatus(200)
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});

it('メンテ中の 503 にも守りのヘッダが付き、残させない', function (): void {
    $this->app->maintenanceMode()->activate([]);

    try {
        $response = $this->get('/')->assertStatus(503);
    } finally {
        $this->app->maintenanceMode()->deactivate();
    }

    assertSecurityHeaders($response);
    assertNoStore($response);
});

describe('本番の Host の絞り', function (): void {
    beforeEach(function (): void {
        // テストの env では Laravel が TrustHosts を効かせないので、production にする
        config(['app.url' => 'https://hirutasu.example.jp']);
        $this->app['env'] = 'production';
    });

    afterEach(function (): void {
        Request::setTrustedHosts([]);
    });

    it('APP_URL の Host は受ける', function (): void {
        $this->get('https://hirutasu.example.jp/')->assertStatus(200);
    });

    it('違う Host とサブドメインは 400 で、守りのヘッダが付く', function (string $host): void {
        $response = $this->get("https://{$host}/")->assertStatus(400);

        assertSecurityHeaders($response);
        assertNoStore($response);
    })->with(['evil.hirutasu.example.jp']);
});
