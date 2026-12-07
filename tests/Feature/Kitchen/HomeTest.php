<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// 弁当屋の「今日」（route は kitchen.home・/kitchen）（設計書 §13-2・K-15・D-52）。今日のお弁当の日と数は DayCountsTest。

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

it('見出しは「今日」で、月の個数を空の形で出し、次のお弁当の日は出さない（明日の画面に出す）', function (): void {
    $response = $this->actingAs(homeTestOwner(), 'kitchen')->get('/kitchen');

    $response->assertStatus(200)
        ->assertSee('<h1>今日</h1>', false)
        ->assertSee('おんたけ弁当')
        ->assertSeeInOrder(['月の個数', 'まだありません'])
        ->assertDontSee('data-next', false);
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
})->with(['name']);
