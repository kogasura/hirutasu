<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// オーナーのホーム（設計書 §13-2・K-10・K-15・D-41）。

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

it('ホームに次のお弁当の日と月の個数を空の形で出す', function (): void {
    $response = $this->actingAs(homeTestOwner(), 'kitchen')->get('/kitchen');

    $response->assertStatus(200)
        ->assertSee('<h1>ホーム</h1>', false)
        ->assertSee('おんたけ弁当')
        ->assertSeeInOrder(['次のお弁当の日', 'まだありません', '月の個数', 'まだありません']);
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

it('下のナビの 1 番目はホームで、ホームにいる印が付く', function (): void {
    $links = homeTestDom($this->actingAs(homeTestOwner(), 'kitchen')->get('/kitchen'))
        ->querySelectorAll('nav.tabbar a');

    $first = $links->item(0);
    expect(trim((string) $first?->textContent))->toBe('ホーム')
        ->and($first?->getAttribute('href'))->toBe(route('kitchen.home'))
        ->and($first?->getAttribute('aria-current'))->toBe('page');

    // ナビの行き先は、ある route だけ（無い route へのリンクを置かない）
    foreach ($links as $link) {
        expect($link->getAttribute('href'))->toStartWith(url('/kitchen'));
    }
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
