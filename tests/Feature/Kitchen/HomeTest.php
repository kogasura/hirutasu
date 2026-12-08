<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// 弁当屋の「今日」（route は kitchen.home・/kitchen）（設計書 §13-2・D-52）。今日のお弁当の日と数は DayCountsTest。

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

it('見出しは「今日」で、次のお弁当の日は出さず（明日の画面に出す）、始める前の店には帯だけを出す（「お店を始めると…」の字は明日にだけ出す）', function (): void {
    $this->actingAs(homeTestOwner(), 'kitchen');

    $this->get('/kitchen')
        ->assertStatus(200)
        ->assertSee('<h1>今日</h1>', false)
        ->assertSee('おんたけ弁当')
        ->assertSee('お店をまだ始めていません')
        ->assertDontSee('お店を始めると')
        ->assertDontSee('data-unlisted', false)
        ->assertDontSee('data-today', false)
        ->assertDontSee('data-next', false);

    $this->get('/kitchen/tomorrow')->assertStatus(200)->assertSee('お店を始めると、ここに次のお弁当の日と数が出ます');
});

it('はじめの情報が済んでいなければ（店の名前が空）、/kitchen/setup への帯を出す', function (): void {
    $owner = homeTestOwner();
    // 登録した直後の店は、店の名前が空（全角の空白だけも空とみなす）
    $owner->kitchen?->forceFill(['name' => '　'])->save();

    $dom = homeTestDom($this->actingAs($owner->refresh(), 'kitchen')->get('/kitchen')
        ->assertSee('はじめの情報がまだです'));
    $link = $dom->querySelector('[data-setup-band] a');

    expect($link?->getAttribute('href'))->toBe(route('kitchen.setup'))
        ->and(route('kitchen.setup'))->toEndWith('/kitchen/setup');
});
