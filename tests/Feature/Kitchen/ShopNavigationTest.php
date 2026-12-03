<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// お店の画面（設計書 §13-2・D-52）からの行き先: 営業する曜日の箱の中の「休業日」と、いちばん下の「ログアウト」。

beforeEach(function (): void {
    $this->kitchen = Kitchen::factory()->create();
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->actingAs($this->owner, 'kitchen');
});

function shopNavTestDom(): HTMLDocument
{
    return HTMLDocument::createFromString((string) test()->get('/kitchen/shop')->assertOk()->getContent(), LIBXML_NOERROR);
}

it('休業日の画面への口を、営業する曜日の箱の中（曜日の一覧のすぐ下）に出す', function (): void {
    $dom = shopNavTestDom();
    $links = $dom->querySelectorAll('a[href="'.route('kitchen.closures').'"]');
    $link = $links->item(0);
    $group = $dom->querySelector('[role="group"][aria-labelledby="f-business_weekdays-label"]');

    expect($links->length)->toBe(1)
        ->and(trim((string) $link?->textContent))->toBe('休業日')
        ->and($group)->not->toBeNull()
        ->and($link?->parentElement?->isSameNode($group))->toBeTrue()
        // 曜日の一覧（チェックの箱）のすぐ下
        ->and($link?->previousElementSibling?->querySelector('input[name="business_weekdays[]"]'))->not->toBeNull()
        // 保存の form の中でも、送るボタンではない（押しても保存の form を送らずに移るだけ）
        ->and($link?->closest('form')?->getAttribute('action'))->toBe(route('kitchen.shop.update'));
});

it('いちばん下に、ログアウトの form を出す', function (): void {
    $dom = shopNavTestDom();
    $forms = iterator_to_array($dom->querySelectorAll('form'));
    $form = $dom->querySelector('form[action="'.route('kitchen.logout').'"]');

    expect($form)->not->toBeNull()
        ->and(trim((string) $form?->querySelector('button[type="submit"]')?->textContent))->toContain('ログアウト')
        // 画面の form の最後
        ->and(end($forms)?->getAttribute('action'))->toBe(route('kitchen.logout'));
});

it('ログアウトの form は POST で送り、CSRF の印を付ける', function (): void {
    $form = shopNavTestDom()->querySelector('form[action="'.route('kitchen.logout').'"]');

    expect(strtoupper((string) $form?->getAttribute('method')))->toBe('POST')
        ->and($form?->querySelector('input[type="hidden"][name="_token"]')?->getAttribute('value'))->toBe(session()->token());
});
