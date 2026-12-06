<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
| 画面の土台を、エラー画面ごとにまとめて確かめる: 共通のレイアウト・noindex・CSS と JS の ?v=。
| エラー画面の CSP は SecurityHeadersTest で確かめる。エラー画面は uiFoundationErrorPage（tests/Pest.php）で出す。
| 見本の部品の一覧（/__ui）は手元だけの物なので、テストの env には無い。
*/

it('エラー画面は共通のレイアウトで出て、公開の前は noindex・CSS と JS に ?v= が付く', function (int $status, string $heading): void {
    config(['hirutasu.launched' => false]);

    $html = (string) uiFoundationErrorPage($this, $status)->assertStatus($status)->getContent();

    expect($html)
        ->toContain('<html lang="ja">')
        ->toContain('<meta name="viewport" content="width=device-width, initial-scale=1">')
        ->toContain('<meta name="color-scheme" content="light">')
        ->toContain('<meta name="robots" content="noindex">')
        ->toContain('<div class="screen">')
        ->toContain('<h1>'.$heading.'</h1>');

    // CSS は読む順（カスケードの順）に並ぶ
    $links = array_map(
        fn (string $path): string => '<link rel="stylesheet" href="/'.$path.'?v='.filemtime(public_path($path)).'">',
        ['css/fonts.css', ...array_map(fn (string $file): string => 'css/'.$file, SCREEN_CSS_FILES)],
    );
    expect($html)->toContain(implode("\n    ", $links));

    // Alpine のファイルは版を書かずに探す（版を上げてもテストを直さない）
    $alpine = glob(public_path('js/vendor/alpinejs-csp-*.min.js')) ?: [];
    expect($alpine)->toHaveCount(1);

    foreach (['js/app.js', 'js/menu-sort.js', 'js/order.js', 'js/vendor/'.basename($alpine[0])] as $path) {
        expect($html)->toContain('<script src="/'.$path.'?v='.filemtime(public_path($path)).'" defer></script>');
    }
})->with([
    '404' => [404, 'ページが見つかりません'],
    '419' => [419, '時間が切れました'],
    '429' => [429, '回数が多すぎます'],
    '500' => [500, 'うまく動きませんでした'],
    '503' => [503, 'いまは使えません'],
]);

it('404 の title は見出しの名前と「昼タス」', function (): void {
    uiFoundationErrorPage($this, 404)->assertStatus(404)
        ->assertSee('<title>ページが見つかりません｜昼タス</title>', false);
});

it('公開の後（launched が true）もエラー画面に <meta> と X-Robots-Tag の noindex を付け続ける', function (int $status): void {
    config(['hirutasu.launched' => true]);

    uiFoundationErrorPage($this, $status)->assertStatus($status)
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertHeader('X-Robots-Tag', 'noindex');
})->with([404, 419, 500, 503]);

describe('見本の部品の一覧（/__ui）', function (): void {
    it('テストの env では route に無い', function (): void {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn (Illuminate\Routing\Route $route): string => $route->uri());

        expect($uris)->not->toContain('__ui');
    });

    it('テストの env では開けない', function (string $method): void {
        $this->call($method, '/__ui')->assertStatus(404);
    })->with(['GET', 'POST']);
});
