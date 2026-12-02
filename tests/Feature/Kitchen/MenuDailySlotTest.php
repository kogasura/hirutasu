<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\DailyMenu;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Scopes\KitchenScope;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| メニューの「日替わりの枠にする」（設計書 §6-2 K-6・K-5）を、オーナーの組の HTTP で確かめる。
| 枠の品目の名前は枠の名前（例: 日替わり A）・値段は枠の値段。日ごとの品名は日替わりの月表で入れる。
| 枠を外すとき、まだ変えられる日（締切の前・D-51）の品名があれば断る。
| 今は 2026-12-10 12:00（JST）に止める。12/11 の締切（12/10 12:00）ちょうどで、12/11 までは変えられない。
*/

/**
 * 品目を scope を外して引き直す。
 */
function dailySlotTestFresh(MenuItem $item): MenuItem
{
    return MenuItem::query()->withoutGlobalScope(KitchenScope::class)->findOrFail($item->id);
}

/**
 * 枠のその日の品名を作る。
 */
function dailySlotTestRow(MenuItem $slot, string $date, string $name = '唐揚げ弁当'): DailyMenu
{
    return DailyMenu::factory()->forItem($slot)->create(['service_date' => $date, 'name' => $name]);
}

/**
 * 直すを送る（直す画面から）。
 *
 * @param  array<string, mixed>  $overrides
 */
function dailySlotTestUpdate(MenuItem $item, array $overrides): TestResponse
{
    return test()->from(route('kitchen.menu.edit', ['menuItem' => $item->id]))
        ->put(route('kitchen.menu.update', ['menuItem' => $item->id]), $overrides + [
            'name' => $item->name,
            'unit_price' => (string) $item->unit_price,
            'tax_category' => $item->tax_category->value,
            'sort_order' => (string) $item->sort_order,
        ]);
}

function dailySlotTestDom(TestResponse $response): HTMLDocument
{
    return HTMLDocument::createFromString((string) $response->assertStatus(200)->getContent(), LIBXML_NOERROR);
}

beforeEach(function (): void {
    // JST の 2026-12-10 12:00
    $this->travelTo(CarbonImmutable::parse('2026-12-10 03:00:00', 'UTC'));

    $this->kitchen = Kitchen::factory()->create(['name' => 'おんたけ弁当']);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->actingAs($this->owner, 'kitchen');
});

describe('足す', function (): void {
    it('足す画面に、外れた「日替わりの枠にする」と、外したときに送る 0 を出す', function (): void {
        $dom = dailySlotTestDom($this->get('/kitchen/menu/create'));
        $form = $dom->querySelector('form[action="'.route('kitchen.menu.store').'"]');

        expect($form?->querySelector('input[type="hidden"][name="is_daily"]')?->getAttribute('value'))->toBe('0')
            ->and($form?->querySelector('input[type="checkbox"][name="is_daily"]')?->getAttribute('value'))->toBe('1')
            ->and($form?->querySelector('input[type="checkbox"][name="is_daily"]')?->hasAttribute('checked'))->toBeFalse()
            ->and((string) $form?->textContent)->toContain('日替わりの枠にする');
    });

    it('印を付けて足すと、枠の名前と値段の日替わりの枠を作り、月表の列に出す', function (): void {
        $this->post('/kitchen/menu', [
            'name' => '日替わり A',
            'unit_price' => '700',
            'sort_order' => '1',
            'is_daily' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect(route('kitchen.menu'));

        $item = MenuItem::query()->withoutGlobalScope(KitchenScope::class)->sole();
        expect($item->is_daily)->toBeTrue()
            ->and($item->name)->toBe('日替わり A')
            ->and($item->unit_price)->toBe(700)
            ->and($item->kitchen_id)->toBe($this->kitchen->id);

        $log = AuditLog::query()->sole();
        expect($log->action)->toBe('menu_item.created')
            ->and($log->metadata)->toEqual(['detail' => ['unitPrice' => 700, 'taxCategory' => 'REDUCED', 'sortOrder' => 1, 'isDaily' => true]]);

        $columns = array_map(
            fn ($node): string => trim((string) $node->textContent),
            iterator_to_array(dailySlotTestDom($this->get('/kitchen/daily'))->querySelectorAll('thead th')),
        );
        expect($columns)->toBe(['日', '日替わり A']);
    });

    it('印が 0 なら枠にしない', function (): void {
        $this->post('/kitchen/menu', ['name' => '唐揚げ弁当', 'unit_price' => '650', 'is_daily' => '0'])
            ->assertSessionHasNoErrors()->assertRedirect(route('kitchen.menu'));

        expect(MenuItem::query()->withoutGlobalScope(KitchenScope::class)->sole()->is_daily)->toBeFalse();
    });

    it('印を送らなければ枠にしない', function (): void {
        $this->post('/kitchen/menu', ['name' => '唐揚げ弁当', 'unit_price' => '650'])
            ->assertSessionHasNoErrors()->assertRedirect(route('kitchen.menu'));

        expect(MenuItem::query()->withoutGlobalScope(KitchenScope::class)->sole()->is_daily)->toBeFalse();
    });

    it('印が 0 か 1 でなければ断り、品目を作らない', function (mixed $value): void {
        $this->from('/kitchen/menu/create')
            ->post('/kitchen/menu', ['name' => '唐揚げ弁当', 'unit_price' => '650', 'is_daily' => $value])
            ->assertRedirect('/kitchen/menu/create')
            ->assertSessionHasErrors(['is_daily' => '日替わりの枠にするかを選び直してください']);

        expect(MenuItem::query()->withoutGlobalScope(KitchenScope::class)->count())->toBe(0)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '2' => ['2'],
        'on' => ['on'],
        '配列' => [['1']],
    ]);
});

describe('一覧', function (): void {
    it('日替わりの枠の品目にだけ「日替わりの枠」の印を出す', function (): void {
        $slot = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id, 'sort_order' => 1]);
        $plain = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => 'のり弁当', 'sort_order' => 2]);

        $dom = dailySlotTestDom($this->get('/kitchen/menu'));
        $rows = iterator_to_array($dom->querySelectorAll('.list > li'));

        expect($rows)->toHaveCount(2)
            ->and(trim((string) $rows[0]->querySelector('.name')?->textContent))->toBe($slot->name)
            ->and(trim((string) $rows[0]->querySelector('[data-daily-slot]')?->textContent))->toBe('日替わりの枠')
            ->and(trim((string) $rows[1]->querySelector('.name')?->textContent))->toBe($plain->name)
            ->and($rows[1]->querySelector('[data-daily-slot]'))->toBeNull();
    });
});

describe('直す', function (): void {
    it('枠の品目の直す画面は、印を付けた形で出す', function (): void {
        $slot = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id]);
        $plain = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id]);

        $checkbox = fn (MenuItem $item) => dailySlotTestDom($this->get(route('kitchen.menu.edit', ['menuItem' => $item->id])))
            ->querySelector('input[type="checkbox"][name="is_daily"]');

        expect($checkbox($slot)?->hasAttribute('checked'))->toBeTrue()
            ->and($checkbox($plain)?->hasAttribute('checked'))->toBeFalse();
    });

    it('印を付けると枠にし、変えた列を監査に書く', function (): void {
        $item = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => '日替わり B']);

        dailySlotTestUpdate($item, ['is_daily' => '1'])->assertSessionHasNoErrors()->assertRedirect(route('kitchen.menu'));

        expect(dailySlotTestFresh($item)->is_daily)->toBeTrue()
            ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['changed' => ['is_daily']]]);
    });

    it('印を送らなければ断り、枠を黙って外さない（印の欄の無い古い画面から送ったとき）', function (): void {
        // 先の日の品名が無い枠（外すのを断る決まりに当たらない）
        $slot = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id, 'unit_price' => 700]);
        $edit = route('kitchen.menu.edit', ['menuItem' => $slot->id]);

        $this->from($edit)
            ->put(route('kitchen.menu.update', ['menuItem' => $slot->id]), [
                'name' => $slot->name,
                'unit_price' => '750',
                'tax_category' => $slot->tax_category->value,
                'sort_order' => (string) $slot->sort_order,
            ])
            ->assertRedirect($edit)
            ->assertSessionHasErrors(['is_daily' => '日替わりの枠にするかを選び直してください']);

        $fresh = dailySlotTestFresh($slot);
        expect($fresh->is_daily)->toBeTrue()
            ->and($fresh->unit_price)->toBe(700)
            ->and(AuditLog::query()->count())->toBe(0);
    });

    it('先の日の品名が無い枠は外せる（締切を過ぎた日の品名は見ない）', function (): void {
        $slot = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id]);
        // 昨日・今日・明日（12/11 の締切は 12/10 12:00 ちょうどで過ぎた）は変えられない日
        dailySlotTestRow($slot, '2026-12-09');
        dailySlotTestRow($slot, '2026-12-10');
        dailySlotTestRow($slot, '2026-12-11');

        dailySlotTestUpdate($slot, ['is_daily' => '0'])->assertSessionHasNoErrors()->assertRedirect(route('kitchen.menu'));

        expect(dailySlotTestFresh($slot)->is_daily)->toBeFalse()
            ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['changed' => ['is_daily']]])
            // 品名の行は消さない
            ->and(DailyMenu::query()->withoutGlobalScope(KitchenScope::class)->count())->toBe(3);
    });

    it('まだ変えられる日の品名が入った枠は、外すのを断り、何も変えない', function (string $date): void {
        $slot = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id, 'unit_price' => 700]);
        dailySlotTestRow($slot, $date);
        $edit = route('kitchen.menu.edit', ['menuItem' => $slot->id]);

        // ほかの列の直しを混ぜても、全部を書かない
        dailySlotTestUpdate($slot, ['is_daily' => '0', 'unit_price' => '750'])
            ->assertRedirect($edit)
            ->assertSessionHasErrors(['is_daily' => '先の日の日替わりの品名が入っているので、枠を外せません。日替わりで品名を消してから外してください']);

        $fresh = dailySlotTestFresh($slot);
        expect($fresh->is_daily)->toBeTrue()
            ->and($fresh->unit_price)->toBe(700)
            ->and(AuditLog::query()->count())->toBe(0);

        // 戻った直す画面は、欄の下に断りの文を出し、印を外した形を残す
        $dom = dailySlotTestDom($this->withCookie((string) config('session.cookie'), session()->getId())->get($edit));
        $checkbox = $dom->querySelector('input[type="checkbox"][name="is_daily"]');
        expect($checkbox?->getAttribute('aria-invalid'))->toBe('true')
            ->and($checkbox?->hasAttribute('checked'))->toBeFalse()
            ->and(trim((string) $dom->getElementById((string) $checkbox?->getAttribute('aria-describedby'))?->textContent))
            ->toBe('＊先の日の日替わりの品名が入っているので、枠を外せません。日替わりで品名を消してから外してください');
    })->with([
        'あさって（締切の前）' => ['2026-12-12'],
        '先の月' => ['2027-03-01'],
    ]);

    it('締切の直前は、明日の品名が入った枠を外すのを断る', function (): void {
        // JST の 2026-12-10 11:59:59.999999（12/11 の締切の直前）
        $this->travelTo(CarbonImmutable::parse('2026-12-10 02:59:59.999999', 'UTC'));
        $slot = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id]);
        dailySlotTestRow($slot, '2026-12-11');

        dailySlotTestUpdate($slot, ['is_daily' => '0'])->assertSessionHasErrors('is_daily');

        expect(dailySlotTestFresh($slot)->is_daily)->toBeTrue()
            ->and(AuditLog::query()->count())->toBe(0);
    });

    it('品名を月表で消すと、外せる', function (): void {
        $slot = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id]);
        dailySlotTestRow($slot, '2026-12-12');

        dailySlotTestUpdate($slot, ['is_daily' => '0'])->assertSessionHasErrors('is_daily');

        $this->put(route('kitchen.daily.update'), ['month' => '2026-12', 'names' => ['2026-12-12' => [$slot->id => '']]])
            ->assertSessionHasNoErrors();
        dailySlotTestUpdate($slot, ['is_daily' => '0'])->assertSessionHasNoErrors()->assertRedirect(route('kitchen.menu'));

        expect(dailySlotTestFresh($slot)->is_daily)->toBeFalse();
    });
});
