<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// お店の画面（設計書 §13-2）からの行き先: 営業する曜日の下の「休業日」と、いちばん下の「ログアウト」。

beforeEach(function (): void {
    $this->kitchen = Kitchen::factory()->create();
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->actingAs($this->owner, 'kitchen');
});

function shopNavTestDom(): HTMLDocument
{
    return HTMLDocument::createFromString((string) test()->get('/kitchen/shop')->assertOk()->getContent(), LIBXML_NOERROR);
}

it('営業する曜日の下に休業日の画面への口を出す', function (): void {
    $dom = shopNavTestDom();
    $link = $dom->querySelector('a[href="'.route('kitchen.closures').'"]');

    expect(trim((string) $link?->textContent))->toBe('休業日')
        // 営業する曜日の欄のすぐ後
        ->and($link?->previousElementSibling?->getAttribute('aria-labelledby'))->toBe('f-business_weekdays-label');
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
