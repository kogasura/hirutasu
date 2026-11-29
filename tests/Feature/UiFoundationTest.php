<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
| 画面の土台を、エラー画面ごとにまとめて確かめる: 共通のレイアウト・noindex・CSS と JS の ?v=・新しい形の CSP。
| 見本の部品の一覧（/__ui）は手元だけの物なので、テストの env には無い。
*/

/**
 * 決まった状態のエラー画面を出す（419・500 は仮の route で起こす。503 はメンテ中にする）。
 */
function uiFoundationErrorPage(TestCase $test, int $status): TestResponse
{
    return match ($status) {
        404 => $test->get('/no-such-page'),
        419 => (function () use ($test): TestResponse {
            Route::get('/__test/expired', fn () => abort(419));

            return $test->get('/__test/expired');
        })(),
        500 => (function () use ($test): TestResponse {
            config(['app.debug' => false]);
            Route::get('/__test/boom', function (): never {
                throw new RuntimeException('テストのための失敗です。');
            });

            return $test->get('/__test/boom');
        })(),
        503 => (function () use ($test): TestResponse {
            app()->maintenanceMode()->activate([]);

            try {
                return $test->get('/');
            } finally {
                app()->maintenanceMode()->deactivate();
            }
        })(),
        default => throw new InvalidArgumentException("用意の無い状態です: {$status}"),
    };
}

it('エラー画面は共通のレイアウトで出て、公開の前は noindex・CSS と JS に ?v=・新しい形の CSP が付く', function (int $status, string $heading): void {
    config(['hirutasu.launched' => false]);

    $response = uiFoundationErrorPage($this, $status)->assertStatus($status);
    $html = (string) $response->getContent();

    expect($html)
        ->toContain('<html lang="ja">')
        ->toContain('<meta name="viewport" content="width=device-width, initial-scale=1">')
        ->toContain('<meta name="color-scheme" content="light">')
        ->toContain('<meta name="robots" content="noindex">')
        ->toContain('<div class="screen">')
        ->toContain('<h1>'.$heading.'</h1>');

    foreach (['css/fonts.css', 'css/app.css'] as $path) {
        expect($html)->toContain('<link rel="stylesheet" href="/'.$path.'?v='.filemtime(public_path($path)).'">');
    }

    foreach (['js/app.js', 'js/vendor/alpinejs-csp-3.17.5.min.js'] as $path) {
        expect($html)->toContain('<script src="/'.$path.'?v='.filemtime(public_path($path)).'" defer></script>');
    }

    $response->assertHeader(
        'Content-Security-Policy',
        "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
            ."font-src 'self'; connect-src 'self'; form-action 'self' https://checkout.stripe.com; "
            ."frame-ancestors 'none'; base-uri 'self'; object-src 'none'",
    );
})->with([
    '404' => [404, 'ページが見つかりません'],
    '419' => [419, '時間が切れました'],
    '500' => [500, 'うまく動きませんでした'],
    '503' => [503, 'いまは使えません'],
]);

it('公開の後（launched が true）はエラー画面にも noindex を付けない', function (int $status): void {
    config(['hirutasu.launched' => true]);

    uiFoundationErrorPage($this, $status)->assertStatus($status)
        ->assertDontSee('name="robots"', false);
})->with([404, 419, 500, 503]);

it('419 は「もう一度押してください」と戻る口を出す', function (): void {
    uiFoundationErrorPage($this, 419)->assertStatus(419)
        ->assertSee('もう一度押してください。')
        ->assertSee('前の画面に戻る');
});

describe('見本の部品の一覧（/__ui）', function (): void {
    it('テストの env では route に無い', function (): void {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn (Illuminate\Routing\Route $route): string => $route->uri());

        expect($uris)->not->toContain('__ui');
    });

    it('テストの env では開けない', function (string $method): void {
        $this->call($method, '/__ui')->assertStatus(404);
    })->with(['GET', 'POST']);
});
