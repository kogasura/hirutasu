<?php

declare(strict_types=1);

use App\Models\Operator;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| 運営者の画面の骨（layouts/ops.blade.php・admin-design §4-1）。
| /ops は現場の一覧へ送る（L-4）。サイドメニューの行き先とログアウト（L-2）・今いる所（L-3）・ログインの前の画面には出さない（L-8）。
*/

it('/ops は現場の一覧へ送る（ホームの画面は無い）', function (): void {
    $this->actingAs(Operator::factory()->create(), 'operator')
        ->get('/ops')
        ->assertRedirect('/ops/sites');
});

it('サイドメニューに 5 つの行き先とログアウトを並べ、今いる所の 1 つにだけ aria-current を付ける', function (string $uri, string $current): void {
    $html = (string) $this->actingAs(Operator::factory()->create(), 'operator')
        ->get($uri)
        ->assertOk()
        ->getContent();

    $nav = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('nav.ops-side');
    expect($nav)->not->toBeNull();

    $links = [];
    foreach ($nav->querySelectorAll('a') as $link) {
        $links[trim((string) $link->textContent)] = (string) $link->getAttribute('href');
    }
    expect($links)->toBe([
        '現場' => route('ops.sites.index'),
        '店' => route('ops.kitchens.index'),
        'ユーザー管理' => route('ops.operators.index'),
    ]);
    // 特商法の表記と決済の準備は、今はメニューに出さない（画面は URL で開ける）
    expect((string) $nav->textContent)->not->toContain('特商法')->not->toContain('決済');

    $selected = $nav->querySelectorAll('[aria-current="page"]');
    expect($selected)->toHaveCount(1)
        ->and(trim((string) $selected->item(0)?->textContent))->toBe($current);

    // ログアウトは POST（CSRF つき）
    $logout = $nav->querySelector('form');
    expect($logout?->getAttribute('method'))->toBe('POST')
        ->and($logout?->getAttribute('action'))->toBe(route('ops.logout'))
        ->and($logout?->querySelector('input[name="_token"]'))->not->toBeNull()
        ->and(trim((string) $logout?->querySelector('button[type="submit"]')?->textContent))->toBe('ログアウト')
        ->and((string) $nav->textContent)->not->toContain('ホーム')
        ->and((string) $nav->textContent)->not->toContain('注文');
})->with([
    '一覧の画面' => ['/ops/operators', 'ユーザー管理'],
    'ユーザー管理のお店の画面も同じ項目' => ['/ops/kitchen-accounts', 'ユーザー管理'],
    '入力の画面は元の一覧の項目' => ['/ops/sites/create', '現場'],
]);

it('ユーザー管理の 2 つの画面は、見出しが「ユーザー管理」で、切り替えの今いる方にだけ aria-current を付ける', function (string $uri, string $current): void {
    $html = (string) $this->actingAs(Operator::factory()->create(), 'operator')
        ->get($uri)
        ->assertOk()
        ->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    expect(trim((string) $dom->querySelector('h1')?->textContent))->toBe('ユーザー管理');

    $tabs = [];
    foreach ($dom->querySelectorAll('nav.ops-tabs a') as $link) {
        $tabs[trim((string) $link->textContent)] = (string) $link->getAttribute('href');
    }
    expect($tabs)->toBe([
        '運営者' => route('ops.operators.index'),
        'お店' => route('ops.kitchen_accounts.index'),
    ]);

    $selected = $dom->querySelectorAll('nav.ops-tabs [aria-current="page"]');
    expect($selected)->toHaveCount(1)
        ->and(trim((string) $selected->item(0)?->textContent))->toBe($current);
})->with([
    '運営者' => ['/ops/operators', '運営者'],
    'お店' => ['/ops/kitchen-accounts', 'お店'],
]);

it('ログインの前の画面には、サイドメニューを出さない', function (): void {
    $this->get('/ops/login')
        ->assertOk()
        ->assertDontSee('ops-side', false)
        ->assertDontSee('css/ops.css', false);
});
