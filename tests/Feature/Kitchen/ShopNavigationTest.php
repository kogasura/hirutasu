<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// お店の画面（設計書 §13-2・D-52・D-63）の「お店の情報」のカード（見せるだけ・「編集する」で直す画面へ）。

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
