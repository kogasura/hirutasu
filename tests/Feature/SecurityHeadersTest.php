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

it('404 の返事にも守りのヘッダが付き、残させない', function (): void {
    $response = $this->get('/no-such-page')->assertStatus(404);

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

it('CSP は自分の所の物だけを読み、インラインを動かさず、form は自分と Stripe の決済画面にだけ送れる', function (): void {
    $csp = (string) $this->get('/')->assertStatus(200)->headers->get('Content-Security-Policy');

    /** @var array<string, string> $directives */
    $directives = collect(explode(';', $csp))
        ->map(fn (string $part): string => trim($part))
        ->filter()
        ->mapWithKeys(function (string $part): array {
            [$name, $value] = array_pad(explode(' ', $part, 2), 2, '');

            return [$name => $value];
        })
        ->all();

    expect($directives)->toBe([
        'default-src' => "'self'",
        'script-src' => "'self'",
        'style-src' => "'self'",
        'img-src' => "'self' data:",
        'font-src' => "'self'",
        'connect-src' => "'self'",
        'form-action' => "'self' https://checkout.stripe.com",
        'frame-ancestors' => "'none'",
        'base-uri' => "'self'",
        'object-src' => "'none'",
    ])
        ->and($csp)->not->toContain('unsafe-inline')
        ->and($csp)->not->toContain('unsafe-eval');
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

it('public を付けない Cache-Control は no-store・private に変わる', function (): void {
    Route::get('/__test/max-age', fn () => response('x')
        ->header('Cache-Control', 'max-age=3600'));

    $response = $this->get('/__test/max-age')->assertStatus(200);

    assertNoStore($response);
    expect($response->headers->hasCacheControlDirective('max-age'))->toBeFalse();
});

it('https の要求には Strict-Transport-Security が付く', function (): void {
    $this->get('https://localhost/')
        ->assertStatus(200)
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});

it('http の要求には Strict-Transport-Security が付かない', function (): void {
    $this->get('http://localhost/')
        ->assertStatus(200)
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('route が自分で付けた X-Powered-By も消える', function (): void {
    Route::get('/__test/powered', fn () => response('x')
        ->header('X-Powered-By', 'PHP/8.5'));

    $this->get('/__test/powered')
        ->assertStatus(200)
        ->assertHeaderMissing('X-Powered-By');
});

it('route が自分で付けたヘッダは上書きしない', function (): void {
    Route::get('/__test/own', fn () => response('x')->withHeaders([
        'X-Frame-Options' => 'SAMEORIGIN',
        'Referrer-Policy' => 'no-referrer',
        'Content-Security-Policy' => "frame-ancestors 'self'",
    ]));

    $this->get('/__test/own')
        ->assertStatus(200)
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'")
        ->assertHeader('X-Content-Type-Options', 'nosniff');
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

it('/health の返事にも守りのヘッダが付き、残させない', function (): void {
    // 心拍が無いので 503 を返すが、ヘッダは状態によらず付く
    $response = $this->get('/health')->assertStatus(503);

    assertSecurityHeaders($response);
    assertNoStore($response);
});

it('大きすぎる POST の 413 にも守りのヘッダが付く', function (): void {
    $response = $this->call('POST', '/', server: ['CONTENT_LENGTH' => (string) (PHP_INT_MAX)])
        ->assertStatus(413);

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
    })->with(['evil.example.com', 'evil.hirutasu.example.jp', 'hirutasu.example.jp.evil.com']);
});
