<?php

declare(strict_types=1);

use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;

/*
| 検索に載せない印（X-Robots-Tag と <meta name="robots">）の判定（SearchIndexing・ユーザーの決定 2026-12-01・D-49）。
| 公開の前は全部の画面に付ける。公開の後は、トップ（public.home・D-102）とお店の登録の画面（public.kitchen.signup）だけ付けない。
| ヘッダと <meta> が同じ判定で出ることを、公開の前と後の登録の画面と、公開の後のほかの画面で確かめる。
| エラー画面の公開の後の noindex は UiFoundationTest で見る（ここでは登録の route の上で起きたエラー画面だけを見る）。
*/

const SEARCH_INDEXING_META = '<meta name="robots" content="noindex">';

// 登録の画面は、自分で登録する入口を開けたときだけある（hirutasu.kitchen_self_signup・D-101）
beforeEach(function (): void {
    config(['hirutasu.kitchen_self_signup' => true]);
});

/**
 * ヘッダと <meta> の両方に noindex が付いていることを確かめる。
 */
function searchIndexingAssertNoindexBoth(TestResponse $response): void
{
    $response->assertHeader('X-Robots-Tag', 'noindex')
        ->assertSee(SEARCH_INDEXING_META, false);
}

/** トップでも登録の画面でもない画面（公開の後も noindex のまま） */
dataset('search_indexing_other_screens', [
    'お店のログイン' => ['/kitchen/login', 200],
]);

describe('公開の前（launched が true でない）', function (): void {
    it('お店の登録の画面とトップにも、ヘッダと <meta> の noindex を付ける', function (mixed $launched): void {
        config(['hirutasu.launched' => $launched]);

        searchIndexingAssertNoindexBoth($this->get('/kitchen/signup')->assertOk());
        searchIndexingAssertNoindexBoth($this->get('/')->assertOk());
    })->with(['true']);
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

    it('トップ（サービスの紹介）も、ヘッダも <meta> も noindex を付けない（D-102）', function (): void {
        $this->get('/')->assertOk()
            ->assertHeaderMissing('X-Robots-Tag')
            ->assertDontSee('name="robots"', false);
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
