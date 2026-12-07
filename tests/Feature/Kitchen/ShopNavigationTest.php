<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// お店の画面（設計書 §13-2・D-52・D-63）の並びと行き先: 上の「営業日」のカード（カレンダーと毎週の休みへの口）と、下の「お店の情報」のカード。ログアウトは右上（AccountMenuTest）。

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

    expect($dom->querySelector('main .k-cal ~ .k-card form[action="'.route('kitchen.shop.update').'"]'))->not->toBeNull()
        ->and($dom->querySelectorAll('a[href="'.route('kitchen.shop.weekdays').'"]'))->toHaveCount(1)
        ->and($form?->querySelector('[name="business_weekdays[]"]'))->toBeNull()
        ->and($form?->querySelector('[name="closed_days_text"]'))->toBeNull()
        ->and($form?->querySelector('a'))->toBeNull()
        ->and($dom->querySelector('a[href="'.route('kitchen.closures').'"]'))->toBeNull();
    $response->assertDontSee('定休日')->assertDontSee('営業する曜日')->assertDontSee('日曜・祝日');
});

it('「営業日」と「お店の情報」を別々のカードに入れ、見出しはカードの頭に置く', function (): void {
    $dom = shopNavTestDom();
    $cards = iterator_to_array($dom->querySelectorAll('main > section.k-card'));

    expect(array_map(fn ($card): string => trim((string) $card->querySelector('h2.k-card__title')?->textContent), $cards))->toBe(['営業日', 'お店の情報'])
        ->and(array_map(fn ($card): ?string => $card->firstElementChild?->tagName, $cards))->toBe(['H2', 'H2'])
        // 誤りのときの戻り先（#shop-info）は「お店の情報」の見出し
        ->and($cards[1]->querySelector('h2')?->getAttribute('id'))->toBe('shop-info')
        ->and($cards[1]->querySelector('form[action="'.route('kitchen.shop.update').'"] button[type="submit"]')?->textContent)->toContain('保存する')
        // 「毎週の休み ›」は「営業日」のカードの下の行
        ->and($cards[0]->lastElementChild?->getAttribute('href'))->toBe(route('kitchen.shop.weekdays'))
        ->and($cards[0]->querySelector('.k-cal__table'))->not->toBeNull();
});

it('本文にログアウトのボタンを置かない（右上の店の名前から開く・AccountMenuTest）', function (): void {
    $dom = shopNavTestDom();

    expect($dom->querySelector('main form[action="'.route('kitchen.logout').'"]'))->toBeNull();
});
