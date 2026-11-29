<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/**
 * 共通のレイアウト（layouts/app.blade.php）で出たことを確かめる。
 */
function assertCommonLayout(TestResponse $response, string $heading): void
{
    $html = (string) $response->getContent();

    expect($html)
        ->toContain('<html lang="ja">')
        ->toContain('<meta name="color-scheme" content="light">')
        ->toContain('<div class="screen">')
        ->toContain('<h1>'.$heading.'</h1>')
        ->toMatch('#<link rel="stylesheet" href="/css/fonts\.css\?v=\d+">#')
        ->toMatch('#<link rel="stylesheet" href="/css/app\.css\?v=\d+">#');
}

describe('エラー画面', function (): void {
    it('404 は共通のレイアウトで出る', function (): void {
        $response = $this->get('/no-such-page')->assertStatus(404);

        assertCommonLayout($response, 'ページが見つかりません');
        $response->assertSee('<title>ページが見つかりません｜昼タス</title>', false);
    });

    it('419 は共通のレイアウトで「もう一度押してください」と戻る口を出す', function (): void {
        Route::get('/__test/expired', fn () => abort(419));

        $response = $this->get('/__test/expired')->assertStatus(419);

        assertCommonLayout($response, '時間が切れました');
        $response->assertSee('もう一度押してください。')
            ->assertSee('前の画面に戻る');
    });

    it('419 の戻る口は、このサイトの前の画面へ向く', function (): void {
        Route::get('/__test/expired', fn () => abort(419));

        $this->get('http://localhost/__test/expired', ['Referer' => 'http://localhost/kitchen/menu'])
            ->assertStatus(419)
            ->assertSee('href="http://localhost/kitchen/menu"', false);
    });

    it('419 の戻る口は、外のサイトから来たときははじめの画面へ向く', function (string $referer): void {
        Route::get('/__test/expired', fn () => abort(419));

        $response = $this->get('http://localhost/__test/expired', ['Referer' => $referer])->assertStatus(419);

        $response->assertSee('<a class="btn btn--fill" href="/">', false);
        expect((string) $response->getContent())->not->toContain('evil');
    })->with([
        'https://evil.example.com/',
        'http://localhost.evil.example.com/x',
        'http://localhost@evil.example.com/x',
        'http://evil.example.com/http://localhost/',
        'https://localhost/kitchen/menu',
    ]);

    it('419 の戻る口は、前の画面が分からないときははじめの画面へ向く', function (): void {
        Route::get('/__test/expired', fn () => abort(419));

        $this->get('/__test/expired')
            ->assertStatus(419)
            ->assertSee('<a class="btn btn--fill" href="/">', false);
    });

    it('429 は共通のレイアウトで出る', function (): void {
        Route::get('/__test/many', fn () => abort(429));

        assertCommonLayout($this->get('/__test/many')->assertStatus(429), '回数が多すぎます');
    });

    it('500 は共通のレイアウトで出て、中の訳を見せない', function (): void {
        config(['app.debug' => false]);
        Route::get('/__test/boom', function (): never {
            throw new RuntimeException('テストのための失敗です。');
        });

        $response = $this->get('/__test/boom')->assertStatus(500);

        assertCommonLayout($response, 'うまく動きませんでした');
        $response->assertDontSee('テストのための失敗です。');
    });

    it('メンテ中の 503 は共通のレイアウトで出る', function (): void {
        $this->app->maintenanceMode()->activate([]);

        try {
            $response = $this->get('/')->assertStatus(503);
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }

        assertCommonLayout($response, 'いまは使えません');
    });
});

it('見出しの名前が無い画面の title は「昼タス」だけ', function (): void {
    $this->get('/')->assertStatus(200)
        ->assertSee('<title>昼タス</title>', false);
});

describe('検索に載せない印', function (): void {
    it('公開の前（launched が true でない）は noindex を付ける', function (mixed $launched): void {
        config(['hirutasu.launched' => $launched]);

        $this->get('/')->assertStatus(200)
            ->assertSee('<meta name="robots" content="noindex">', false);
    })->with([false, null, 'true', 1]);

    it('公開の後（launched が true）は noindex を付けない', function (): void {
        config(['hirutasu.launched' => true]);

        $this->get('/')->assertStatus(200)
            ->assertDontSee('name="robots"', false);
    });

    it('エラー画面にも noindex を付ける', function (): void {
        config(['hirutasu.launched' => false]);

        $this->get('/no-such-page')->assertStatus(404)
            ->assertSee('<meta name="robots" content="noindex">', false);
    });
});

it('CSS と JS の URL にファイルの更新時刻が付く', function (): void {
    $html = (string) $this->get('/')->assertStatus(200)->getContent();

    foreach (['css/fonts.css', 'css/app.css'] as $path) {
        expect($html)->toContain('href="/'.$path.'?v='.filemtime(public_path($path)).'"');
    }

    foreach (['js/app.js', 'js/vendor/alpinejs-csp-3.17.5.min.js'] as $path) {
        expect($html)->toContain('<script src="/'.$path.'?v='.filemtime(public_path($path)).'" defer></script>');
    }

    // app.js を Alpine の本体より先に読む
    expect(strpos($html, '/js/app.js'))->toBeLessThan(strpos($html, '/js/vendor/alpinejs-csp-'));
});
