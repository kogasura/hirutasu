<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// お店の画面（設計書 §13-2・D-52・D-63）の並びと行き先: 上の「営業日」のカード（カレンダーと毎週の休みへの口）と、下の「お店の情報」のカード（見せるだけ・「編集する」で直す画面へ）。ログアウトは右上（AccountMenuTest）。

beforeEach(function (): void {
    $this->kitchen = Kitchen::factory()->create();
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->actingAs($this->owner, 'kitchen');
});

function shopNavTestDom(): HTMLDocument
{
    return HTMLDocument::createFromString((string) test()->get('/kitchen/shop')->assertOk()->getContent(), LIBXML_NOERROR);
}

/**
 * お店の情報のカードの欄（欄の名前 => 見せている値）。
 *
 * @return array<string, string>
 */
function shopNavTestInfo(): array
{
    $rows = [];
    foreach (shopNavTestDom()->querySelectorAll('.k-info > div') as $row) {
        $rows[trim((string) $row->querySelector('dt')?->textContent)] = (string) $row->querySelector('dd')?->textContent;
    }

    return $rows;
}

it('いちばん上に営業日のカレンダーと毎週の休みへの口を出し、お店の画面に form の欄・営業する曜日・定休日・休業日の口を出さない（D-63）', function (): void {
    $this->kitchen->forceFill(['closed_days_text' => '日曜・祝日'])->save();
    $response = $this->get('/kitchen/shop')->assertOk();
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);

    expect($dom->querySelectorAll('a[href="'.route('kitchen.shop.weekdays').'"]'))->toHaveCount(1)
        // お店の情報は見せるだけ。直すのは「編集する」の画面
        ->and($dom->querySelector('form[action="'.route('kitchen.shop.update').'"]'))->toBeNull()
        ->and($dom->querySelector('main input, main textarea, main select'))->toBeNull()
        ->and($dom->querySelector('a[href="'.route('kitchen.closures').'"]'))->toBeNull();
    $response->assertDontSee('定休日')->assertDontSee('営業する曜日')->assertDontSee('日曜・祝日');
});

it('「営業日」と「お店の情報」を別々のカードに入れ、見出しはカードの頭に置く', function (): void {
    $dom = shopNavTestDom();
    $cards = iterator_to_array($dom->querySelectorAll('main > section.k-card'));

    expect(array_map(fn ($card): string => trim((string) $card->querySelector('h2.k-card__title')?->textContent), $cards))->toBe(['営業日', 'お店の情報'])
        ->and($cards[0]->firstElementChild?->tagName)->toBe('H2')
        // 「お店の情報」の頭は、見出しと右の「編集する」
        ->and($cards[1]->firstElementChild?->getAttribute('class'))->toBe('k-card__head')
        ->and($cards[1]->querySelector('.k-card__head > h2')?->getAttribute('id'))->toBe('shop-info')
        ->and($cards[1]->querySelector('.k-card__head > h2 + a')?->getAttribute('href'))->toBe(route('kitchen.shop.edit'))
        // 「毎週の休み ›」は「営業日」のカードの下の行
        ->and($cards[0]->lastElementChild?->getAttribute('href'))->toBe(route('kitchen.shop.weekdays'))
        ->and($cards[0]->querySelector('.k-cal__table'))->not->toBeNull();
});

it('「編集する」は外枠のボタンで、読み上げは「お店の情報を編集する」', function (): void {
    $edit = shopNavTestDom()->querySelector('.k-card__head a');

    expect($edit?->getAttribute('class'))->toBe('btn btn--outline btn--auto')
        ->and(trim((string) $edit?->textContent))->toBe('お店の情報を編集する')
        ->and($edit?->querySelector('.sr')?->textContent)->toBe('お店の情報を');
});

it('お店の情報のカードに、今の値を欄の名前と並べて見せる', function (): void {
    $this->kitchen->forceFill([
        'name' => 'おんたけ弁当',
        'notify_email' => 'order@ontake.example.jp',
        'phone' => '0264-12-3456',
        'prefecture' => 20,
        'address' => '木曽郡木曽町福島 1-2',
        'hours' => '6:00〜14:00',
        'intro' => "  木曽のお米で作ります。\n毎朝炊きます。",
    ])->save();
    $rows = shopNavTestInfo();

    expect($rows)->toBe([
        '店の名前' => 'おんたけ弁当',
        '発注の知らせの宛先' => 'order@ontake.example.jp',
        '電話' => '0264-12-3456',
        '都道府県' => '長野県',
        '所在地' => '木曽郡木曽町福島 1-2',
        '営業時間' => '6:00〜14:00',
        // 紹介文は改行と行頭の字下げをそのまま（.k-info__intro の pre-wrap で見せる）
        '紹介文' => "  木曽のお米で作ります。\n毎朝炊きます。",
    ])
        ->and(shopNavTestDom()->querySelector('.k-info dd.k-info__intro'))->not->toBeNull();
});

it('空の欄は「入れていない」、都道府県は「選んでいない」と出す', function (): void {
    $this->kitchen->forceFill(['phone' => null, 'prefecture' => null, 'address' => null, 'hours' => '　', 'intro' => null])->save();
    $rows = shopNavTestInfo();

    expect([$rows['電話'], $rows['都道府県'], $rows['所在地'], $rows['営業時間'], $rows['紹介文']])
        ->toBe(['入れていない', '選んでいない', '入れていない', '入れていない', '入れていない'])
        ->and(shopNavTestDom()->querySelector('.k-info__intro'))->toBeNull();
});

it('見せる値はエスケープする', function (): void {
    $this->kitchen->forceFill(['hours' => '<b>6時</b>', 'intro' => '<script>x</script>'])->save();
    $html = (string) $this->get('/kitchen/shop')->assertOk()->getContent();

    expect($html)->not->toContain('<b>6時</b>')
        ->and($html)->not->toContain('<script>x</script>')
        ->and(shopNavTestInfo()['営業時間'])->toBe('<b>6時</b>');
});

it('保存の知らせは「お店の情報」のカードの頭の下に出す', function (): void {
    $this->put('/kitchen/shop', [
        'name' => 'おんたけ弁当',
        'notify_email' => 'order@ontake.example.jp',
        'phone' => '0264-12-3456',
    ])->assertRedirect(route('kitchen.shop'))->assertSessionHasNoErrors();
    $notice = shopNavTestDom()->querySelector('section.k-card .k-card__head + .notice');

    expect(trim((string) $notice?->textContent))->toBe('保存しました')
        ->and($notice?->getAttribute('role'))->toBe('status');
});

it('誤りのときは、お店の情報を編集する画面へ戻し、欄の下に誤りを出す', function (): void {
    $this->from('/kitchen/shop/edit')
        ->put('/kitchen/shop', ['name' => '', 'notify_email' => 'order@ontake.example.jp'])
        ->assertRedirect(route('kitchen.shop.edit'));
    $html = (string) $this->get('/kitchen/shop/edit')->assertOk()->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    expect($dom->querySelector('form[action="'.route('kitchen.shop.update').'"] #f-name')?->getAttribute('aria-invalid'))->toBe('true')
        ->and($html)->toContain('店の名前を入れてください')
        // 戻るはお店
        ->and($dom->querySelector('header a.back')?->getAttribute('href'))->toBe(route('kitchen.shop'));
});

it('本文にログアウトのボタンを置かない（右上の店の名前から開く・AccountMenuTest）', function (): void {
    $dom = shopNavTestDom();

    expect($dom->querySelector('main form[action="'.route('kitchen.logout').'"]'))->toBeNull();
});
