<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// 弁当屋の「今日」（route は kitchen.home・/kitchen）と下のナビ（設計書 §13-2・K-15・D-52）。今日のお弁当の日と数は DayCountsTest。

/**
 * はじめの情報が済んだオーナー（店の名前・氏名・電話がある）。
 */
function homeTestOwner(): KitchenAccount
{
    $kitchen = Kitchen::factory()->create(['name' => 'おんたけ弁当']);

    return KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]);
}

/**
 * 200 の応答の HTML を読む。
 */
function homeTestDom(TestResponse $response): HTMLDocument
{
    return HTMLDocument::createFromString((string) $response->assertStatus(200)->getContent(), LIBXML_NOERROR);
}

it('ログインしていないと /kitchen/login へ戻す', function (): void {
    $this->get('/kitchen')->assertRedirect('/kitchen/login');
});

it('見出しは「今日」で、月の個数を空の形で出し、次のお弁当の日は出さない（明日の画面に出す）', function (): void {
    $response = $this->actingAs(homeTestOwner(), 'kitchen')->get('/kitchen');

    $response->assertStatus(200)
        ->assertSee('<h1>今日</h1>', false)
        ->assertSee('おんたけ弁当')
        ->assertSeeInOrder(['月の個数', 'まだありません'])
        ->assertDontSee('次のお弁当の日');
});

it('はじめの情報が済んでいれば、案内の帯を出さない', function (): void {
    $this->actingAs(homeTestOwner(), 'kitchen')->get('/kitchen')
        ->assertStatus(200)
        ->assertDontSee('data-setup-band', false)
        ->assertDontSee('はじめの情報がまだです');
});

it('はじめの情報が済んでいなければ、/kitchen/setup への帯を出す', function (string $missing): void {
    $owner = homeTestOwner();

    if ($missing === 'name') {
        // 登録した直後の店は、店の名前が空（全角の空白だけも空とみなす）
        $owner->kitchen?->forceFill(['name' => '　'])->save();
    } else {
        $owner->forceFill([$missing => null])->save();
    }

    $dom = homeTestDom($this->actingAs($owner->refresh(), 'kitchen')->get('/kitchen')
        ->assertSee('はじめの情報がまだです'));
    $link = $dom->querySelector('[data-setup-band] a');

    expect($link?->getAttribute('href'))->toBe(route('kitchen.setup'))
        ->and(route('kitchen.setup'))->toEndWith('/kitchen/setup');
})->with(['name', 'owner_name', 'owner_phone']);

it('下のナビは「今日・明日・メニュー・お店」の 4 つで、この順にそれぞれの画面へ行く', function (): void {
    $links = homeTestDom($this->actingAs(homeTestOwner(), 'kitchen')->get('/kitchen'))
        ->querySelectorAll('nav.tabbar a');

    $tabs = [];
    foreach ($links as $link) {
        $tabs[] = [trim((string) $link->textContent), $link->getAttribute('href')];
    }

    expect($tabs)->toBe([
        ['今日', route('kitchen.home')],
        ['明日', route('kitchen.tomorrow')],
        ['メニュー', route('kitchen.menu')],
        ['お店', route('kitchen.shop')],
    ])
        // 今日は /kitchen のまま（ログインの後の行き先）
        ->and(route('kitchen.home'))->toBe(url('/kitchen'))
        ->and(route('kitchen.tomorrow'))->toBe(url('/kitchen/tomorrow'));
});

it('下のナビの今いる画面にだけ印（aria-current）が付く', function (string $path, string $current): void {
    $links = homeTestDom($this->actingAs(homeTestOwner(), 'kitchen')->get($path))
        ->querySelectorAll('nav.tabbar a');

    $marked = [];
    foreach ($links as $link) {
        if ($link->getAttribute('aria-current') === 'page') {
            $marked[] = trim((string) $link->textContent);
        }
    }

    expect($marked)->toBe([$current]);
})->with([
    '今日' => ['/kitchen', '今日'],
    '明日' => ['/kitchen/tomorrow', '明日'],
    'メニュー' => ['/kitchen/menu', 'メニュー'],
    'お店' => ['/kitchen/shop', 'お店'],
]);

it('ログインの後に開くのは「今日」', function (): void {
    $account = homeTestOwner();
    $account->forceFill(['email' => 'today@hirutasu.example.jp'])->save();

    $this->get('/kitchen/login')->assertOk();
    $this->post('/kitchen/login', ['_token' => session()->token(), 'email' => 'today@hirutasu.example.jp', 'password' => 'password'])
        ->assertRedirect(route('kitchen.home'));

    $this->get(route('kitchen.home'))->assertSee('<h1>今日</h1>', false);
});

it('はじめの情報の画面には下のナビを出さない（登録の流れの途中）', function (): void {
    $dom = homeTestDom($this->actingAs(homeTestOwner(), 'kitchen')->get('/kitchen/setup')
        ->assertSee('<h1>はじめの情報</h1>', false));

    expect($dom->querySelector('nav.tabbar'))->toBeNull();
});

it('店の名前が空白だけなら、appbar に店の名前の添え字を出さない', function (): void {
    $owner = homeTestOwner();
    $owner->kitchen?->forceFill(['name' => '　'])->save();

    $dom = homeTestDom($this->actingAs($owner->refresh(), 'kitchen')->get('/kitchen')
        ->assertSee('はじめの情報がまだです'));

    expect($dom->querySelector('.shopname'))->toBeNull();
});
