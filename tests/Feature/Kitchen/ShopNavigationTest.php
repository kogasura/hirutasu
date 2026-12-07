<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// お店の画面（設計書 §13-2・D-52・D-63）の並びと行き先: いちばん上の営業日のカレンダー（毎週の休みへの口）と、いちばん下の「ログアウト」。

beforeEach(function (): void {
    $this->kitchen = Kitchen::factory()->create();
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->actingAs($this->owner, 'kitchen');
});

function shopNavTestDom(): HTMLDocument
{
    return HTMLDocument::createFromString((string) test()->get('/kitchen/shop')->assertOk()->getContent(), LIBXML_NOERROR);
}

it('いちばん上に営業日のカレンダーと毎週の休みへの口を出し、お店の情報の form には営業する曜日・定休日・休業日の口を出さない（D-63）', function (): void {
    $this->kitchen->forceFill(['closed_days_text' => '日曜・祝日'])->save();
    $response = $this->get('/kitchen/shop')->assertOk();
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    $form = $dom->querySelector('form[action="'.route('kitchen.shop.update').'"]');

    expect($dom->querySelector('main .k-cal ~ form[action="'.route('kitchen.shop.update').'"]'))->not->toBeNull()
        ->and($dom->querySelectorAll('a[href="'.route('kitchen.shop.weekdays').'"]'))->toHaveCount(1)
        ->and($form?->querySelector('[name="business_weekdays[]"]'))->toBeNull()
        ->and($form?->querySelector('[name="closed_days_text"]'))->toBeNull()
        ->and($form?->querySelector('a'))->toBeNull()
        ->and($dom->querySelector('a[href="'.route('kitchen.closures').'"]'))->toBeNull();
    $response->assertDontSee('定休日')->assertDontSee('営業する曜日')->assertDontSee('日曜・祝日');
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
