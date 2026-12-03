<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\DailyMenu;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Scopes\KitchenScope;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| 日替わりを一旦なくした（D-53・ユーザーの決定 2026-12-03）ことを、オーナーの組の HTTP で確かめる。
| 日替わりの画面は無く、メニューに入口と枠の印が無く、品目の form は日替わりの枠の印（is_daily）を受けない。
| 表（daily_menus）と列（menu_items.is_daily）は戻すときのために残すので、アプリは読まず書かない。
*/

function menuWithoutDailyDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

function menuWithoutDailyItem(int $id): MenuItem
{
    return MenuItem::query()->withoutGlobalScope(KitchenScope::class)->findOrFail($id);
}

beforeEach(function (): void {
    $this->kitchen = Kitchen::factory()->create();
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->actingAs($this->owner, 'kitchen');
});

it('日替わりの画面（GET・PUT /kitchen/daily）は無い', function (): void {
    $slot = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id]);

    $this->get('/kitchen/daily')->assertNotFound();
    $this->put('/kitchen/daily', ['month' => '2026-12', 'names' => ['2026-12-10' => [$slot->id => '唐揚げ弁当']]])->assertNotFound();

    expect(DailyMenu::query()->withoutGlobalScope(KitchenScope::class)->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('メニューの一覧に日替わりの入口と枠の印を出さず、印の付いた品目もふつうの品目として出す', function (): void {
    MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id]);

    $response = $this->get('/kitchen/menu')->assertOk();
    $dom = menuWithoutDailyDom((string) $response->getContent());

    expect(array_map(fn ($node): string => trim((string) $node->textContent), iterator_to_array($dom->querySelectorAll('.list .name'))))->toBe(['日替わり A'])
        ->and($dom->querySelector('a[href*="/kitchen/daily"]'))->toBeNull()
        ->and($dom->querySelector('[data-daily-slot]'))->toBeNull()
        ->and((string) $response->getContent())->not->toContain('日替わりの枠');
});

it('足す画面と直す画面に、日替わりの枠の印の欄を出さない', function (): void {
    $slot = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id]);

    foreach (['/kitchen/menu/create', route('kitchen.menu.edit', ['menuItem' => $slot->id])] as $url) {
        $response = $this->get($url)->assertOk();

        expect(menuWithoutDailyDom((string) $response->getContent())->querySelector('[name="is_daily"]'))->toBeNull()
            ->and((string) $response->getContent())->not->toContain('日替わりの枠');
    }
});

it('足すときに日替わりの枠の印を送られても受けず、枠にしない（監査にも書かない）', function (): void {
    $this->post('/kitchen/menu', ['name' => '唐揚げ弁当', 'unit_price' => '650', 'tax_category' => 'REDUCED', 'sort_order' => '1', 'is_daily' => '1'])
        ->assertRedirect(route('kitchen.menu'));

    $item = MenuItem::query()->withoutGlobalScope(KitchenScope::class)->sole();

    expect($item->is_daily)->toBeFalse()
        ->and(AuditLog::query()->sole()->metadata)->toEqual(['detail' => ['unitPrice' => 650, 'taxCategory' => 'REDUCED', 'sortOrder' => 1]]);
});

it('直すときは日替わりの枠の印を送らなくても通り、送られても列を書き換えない', function (?string $isDaily): void {
    $slot = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id, 'unit_price' => 700]);
    // 前の版の画面から送ったとき（印の欄が残っている）も、今の画面から送ったとき（欄が無い）も同じ
    $input = ['name' => '日替わり A', 'unit_price' => '720', 'tax_category' => 'REDUCED', 'sort_order' => '0'];

    if ($isDaily !== null) {
        $input['is_daily'] = $isDaily;
    }

    $this->put(route('kitchen.menu.update', ['menuItem' => $slot->id]), $input)
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('kitchen.menu'));

    expect(menuWithoutDailyItem($slot->id)->unit_price)->toBe(720)
        ->and(menuWithoutDailyItem($slot->id)->is_daily)->toBeTrue()
        ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['changed' => ['unit_price']]]);
})->with([
    '送らない' => [null],
    '0' => ['0'],
    '1' => ['1'],
]);
