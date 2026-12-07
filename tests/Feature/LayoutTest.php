<?php

declare(strict_types=1);

/*
| 共通のレイアウトで出ることと noindex・?v= は UiFoundationTest で確かめる。ここはそれ以外を見る。
| エラー画面は uiFoundationErrorPage（tests/Pest.php）で出す。
*/

describe('エラー画面', function (): void {
    it('419 の戻る口は、このサイトの前の画面へ向く', function (): void {
        uiFoundationErrorPage($this, 419, ['Referer' => 'http://localhost/kitchen/menu'])
            ->assertStatus(419)
            ->assertSee('href="http://localhost/kitchen/menu"', false);
    });

    it('419 の戻る口は、外のサイトから来たときははじめの画面へ向く', function (string $referer): void {
        $response = uiFoundationErrorPage($this, 419, ['Referer' => $referer])->assertStatus(419);

        $response->assertSee('<a class="btn btn--fill" href="/">', false);
        expect((string) $response->getContent())->not->toContain('evil');
    })->with([
        'http://localhost@evil.example.com/x',
    ]);

    it('500 は中の訳を見せない', function (): void {
        uiFoundationErrorPage($this, 500)->assertStatus(500)
            ->assertDontSee('テストのための失敗です。');
    });
});

it('部品の JS を app.js → menu-sort.js → order.js の順に、Alpine の本体より先に読み、SortableJS は読まない（メニューの一覧でだけ読む）', function (): void {
    $html = (string) $this->get('/')->assertStatus(200)->getContent();

    $positions = array_map(
        fn (string $path): int|false => strpos($html, $path),
        ['/js/app.js', '/js/menu-sort.js', '/js/order.js', '/js/vendor/alpinejs-csp-'],
    );

    $sorted = $positions;
    sort($sorted);

    expect($positions)->each->toBeInt()
        ->and($positions)->toBe($sorted)
        ->and($html)->not->toContain('/js/vendor/sortablejs-');
});
