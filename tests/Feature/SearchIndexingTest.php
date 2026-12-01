<?php

declare(strict_types=1);

use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;

/*
| 検索に載せない印（X-Robots-Tag と <meta name="robots">）の判定（SearchIndexing・ユーザーの決定 2026-12-01・D-49）。
| 公開の前は全部の画面に付ける。公開の後は、お店の登録の画面（public.kitchen.signup）だけ付けない。
| ヘッダと <meta> が同じ判定で出ることを、launched の 2 つ × 登録の画面とほかの画面で確かめる。
| エラー画面の公開の後の noindex は UiFoundationTest で見る（ここでは登録の route の上で起きたエラー画面だけを見る）。
*/

const SEARCH_INDEXING_META = '<meta name="robots" content="noindex">';

/**
 * ヘッダと <meta> の両方に noindex が付いていることを確かめる。
 */
function searchIndexingAssertNoindexBoth(TestResponse $response): void
{
    $response->assertHeader('X-Robots-Tag', 'noindex')
        ->assertSee(SEARCH_INDEXING_META, false);
}

/** 登録の画面ではない画面（公開の後も noindex のまま） */
dataset('search_indexing_other_screens', [
    'トップ' => ['/', 200],
    'お店のログイン' => ['/kitchen/login', 200],
    '登録のメールを送った画面' => ['/kitchen/signup/sent', 200],
    '登録の決まり' => ['/kitchen/terms', 200],
    '登録の下の無いページ' => ['/kitchen/signup/no-such-page', 404],
]);

describe('公開の前（launched が true でない）', function (): void {
    it('お店の登録の画面にも、ヘッダと <meta> の noindex を付ける', function (mixed $launched): void {
        config(['hirutasu.launched' => $launched]);

        searchIndexingAssertNoindexBoth($this->get('/kitchen/signup')->assertOk());
    })->with([false, null, 'true', 1]);

    it('ほかの画面にも、ヘッダと <meta> の noindex を付ける', function (string $path, int $status): void {
        config(['hirutasu.launched' => false]);

        searchIndexingAssertNoindexBoth($this->get($path)->assertStatus($status));
    })->with('search_indexing_other_screens');
});

describe('公開の後（launched が true）', function (): void {
    beforeEach(function (): void {
        config(['hirutasu.launched' => true]);
    });

    it('お店の登録の画面だけは、ヘッダも <meta> も noindex を付けない', function (): void {
        $this->get('/kitchen/signup')->assertOk()
            ->assertSee('<form', false)
            ->assertHeaderMissing('X-Robots-Tag')
            ->assertDontSee('name="robots"', false);
    });

    it('お店の登録の画面は、HEAD でもヘッダの noindex を付けない', function (): void {
        $this->call('HEAD', '/kitchen/signup')->assertOk()
            ->assertHeaderMissing('X-Robots-Tag');
    });

    it('お店の登録の画面で例外が起きたら、500 のエラー画面にヘッダと <meta> の noindex を付ける', function (): void {
        config(['app.debug' => false]);
        View::composer('kitchen.signup', function (): never {
            throw new RuntimeException('テストのための失敗です。');
        });

        searchIndexingAssertNoindexBoth($this->get('/kitchen/signup')->assertStatus(500));
    });

    it('ほかの画面には、ヘッダと <meta> の noindex を付け続ける', function (string $path, int $status): void {
        searchIndexingAssertNoindexBoth($this->get($path)->assertStatus($status));
    })->with('search_indexing_other_screens');
});
