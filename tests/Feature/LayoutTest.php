<?php

declare(strict_types=1);

use Dom\HTMLDocument;

/*
| 共通のレイアウトで出ることと noindex・?v= は UiFoundationTest で確かめる。ここはそれ以外を見る。
| エラー画面は uiFoundationErrorPage（tests/Pest.php）で出す。
*/

describe('エラー画面', function (): void {
    it('419 は「もう一度押してください」と戻る口を出す', function (): void {
        uiFoundationErrorPage($this, 419)->assertStatus(419)
            ->assertSee('もう一度押してください。')
            ->assertSee('前の画面に戻る');
    });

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
        'https://evil.example.com/',
        'http://localhost.evil.example.com/x',
        'http://localhost@evil.example.com/x',
        'http://evil.example.com/http://localhost/',
        'https://localhost/kitchen/menu',
    ]);

    it('419 の戻る口は、前の画面が分からないときははじめの画面へ向く', function (): void {
        uiFoundationErrorPage($this, 419)
            ->assertStatus(419)
            ->assertSee('<a class="btn btn--fill" href="/">', false);
    });

    it('500 は中の訳を見せない', function (): void {
        uiFoundationErrorPage($this, 500)->assertStatus(500)
            ->assertDontSee('テストのための失敗です。');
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

    it('公開の後（launched が true）も、トップには <meta> と X-Robots-Tag の noindex を付け続ける', function (): void {
        config(['hirutasu.launched' => true]);

        $this->get('/')->assertStatus(200)
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertHeader('X-Robots-Tag', 'noindex');
    });
});

it('app.js を Alpine の本体より先に読む', function (): void {
    $html = (string) $this->get('/')->assertStatus(200)->getContent();

    expect(strpos($html, '/js/app.js'))->toBeLessThan(strpos($html, '/js/vendor/alpinejs-csp-'));
});

it('線のアイコンの束に、足りなかった物（減らす・閉じる・印刷・QR・外へのリンク・ログアウト）も入り、全部 24 の枠で線の太さを持たない', function (): void {
    $html = (string) $this->get('/')->assertStatus(200)->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    $ids = [];

    foreach ($dom->querySelectorAll('svg.sprite symbol') as $symbol) {
        $ids[] = $symbol->getAttribute('id');
        // 線の太さは CSS の .ico（1.75）でそろえる。symbol の中で決めない
        expect($symbol->getAttribute('viewBox'))->toBe('0 0 24 24')
            ->and($symbol->querySelector('[stroke-width]'))->toBeNull();
    }

    expect($ids)->toContain('i-minus', 'i-close', 'i-print', 'i-qr', 'i-external', 'i-logout', 'i-info', 'i-plus')
        ->and($ids)->toBe(array_values(array_unique($ids)));
});
