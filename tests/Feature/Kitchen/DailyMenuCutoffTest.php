<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\DailyMenu;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Scopes\KitchenScope;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| 日替わりの締切（設計書 §6-2 K-6・D-51・ユーザーの決定 2026-12-02）を、オーナーの組の HTTP で確かめる。
| 締切（前日 12:00 JST・CutoffPolicy）を過ぎた日の品名は変えられない。締切ちょうどは過ぎた側。
| 月表は過ぎた日を字だけで出す。保存は過ぎた日の値を送られても書かない（断らずに飛ばし、ほかの日は書く）。
| 過ぎた日に今と違う値が送られていれば、黙らずに「締切を過ぎた日は保存しませんでした」と知らせる。
| 12/11 の締切は 12/10 12:00（JST）= 12/10 03:00（UTC）。
*/

/**
 * 枠のその日の品名（無ければ null）。
 */
function dailyCutoffTestName(MenuItem $slot, string $date): ?string
{
    return DailyMenu::query()->withoutGlobalScope(KitchenScope::class)
        ->where('menu_item_id', $slot->id)->where('service_date', $date)->first()?->name;
}

function dailyCutoffTestDom(): HTMLDocument
{
    return HTMLDocument::createFromString((string) test()->get('/kitchen/daily')->assertStatus(200)->getContent(), LIBXML_NOERROR);
}

function dailyCutoffTestCell(HTMLDocument $dom, string $date, MenuItem $slot): ?Element
{
    return $dom->querySelector('input[name="names['.$date.']['.$slot->id.']"]');
}

/**
 * @param  array<string, array<int, mixed>>  $names
 */
function dailyCutoffTestSave(array $names): TestResponse
{
    return test()->from(route('kitchen.daily', ['month' => '2026-12']))
        ->put(route('kitchen.daily.update'), ['month' => '2026-12', 'names' => $names]);
}

beforeEach(function (): void {
    $this->kitchen = Kitchen::factory()->create();
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->slot = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id]);
    $this->actingAs($this->owner, 'kitchen');
});

describe('月表', function (): void {
    it('締切の前は、明日の欄を入れられる', function (): void {
        // JST 12/10 11:59:59.999999
        $this->travelTo(CarbonImmutable::parse('2026-12-10 02:59:59.999999', 'UTC'));

        $dom = dailyCutoffTestDom();

        expect(dailyCutoffTestCell($dom, '2026-12-10', $this->slot))->toBeNull()
            ->and(dailyCutoffTestCell($dom, '2026-12-11', $this->slot))->not->toBeNull();
    });

    it('締切ちょうどから、明日は字だけで出し、あさってからは入れられる', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 03:00:00', 'UTC'));
        DailyMenu::factory()->forItem($this->slot)->create(['service_date' => '2026-12-11', 'name' => '明日の弁当']);

        $dom = dailyCutoffTestDom();
        $row = dailyCutoffTestCell($dom, '2026-12-12', $this->slot)?->closest('tr')?->previousElementSibling;

        expect(dailyCutoffTestCell($dom, '2026-12-11', $this->slot))->toBeNull()
            ->and(dailyCutoffTestCell($dom, '2026-12-12', $this->slot))->not->toBeNull()
            // 明日の行は、保存した品名を字で出す
            ->and((string) $row?->textContent)->toContain('明日の弁当');
    });

    it('ⓘ に締切を過ぎた日は変えられないと出す', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 03:00:00', 'UTC'));

        $this->get('/kitchen/daily')->assertStatus(200)->assertSee('締切（前日 12:00）を過ぎた日は変えられません。');
    });
});

describe('保存', function (): void {
    it('締切の前なら、明日の品名を書く', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 02:59:59.999999', 'UTC'));

        dailyCutoffTestSave(['2026-12-11' => [$this->slot->id => '明日の弁当']])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('notice.text', '保存しました');

        expect(dailyCutoffTestName($this->slot, '2026-12-11'))->toBe('明日の弁当');
    });

    it('締切を過ぎた日は、足す・直す・消すを送られても書かず、ほかの日だけを書く', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 03:00:00', 'UTC'));
        $other = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id, 'name' => '日替わり B']);
        DailyMenu::factory()->forItem($this->slot)->create(['service_date' => '2026-12-11', 'name' => '明日の弁当']);
        DailyMenu::factory()->forItem($other)->create(['service_date' => '2026-12-11', 'name' => '明日の焼き鮭']);

        dailyCutoffTestSave([
            '2026-12-11' => [$this->slot->id => '書き換え', $other->id => ''],
            '2026-12-12' => [$this->slot->id => 'あさっての弁当'],
        ])->assertRedirect(route('kitchen.daily', ['month' => '2026-12']))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('notice.text', '保存しました。締切を過ぎた日は保存しませんでした')
            ->assertSessionHas('notice.tone', 'alert');

        expect(dailyCutoffTestName($this->slot, '2026-12-11'))->toBe('明日の弁当')
            ->and(dailyCutoffTestName($other, '2026-12-11'))->toBe('明日の焼き鮭')
            ->and(dailyCutoffTestName($this->slot, '2026-12-12'))->toBe('あさっての弁当')
            ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['month' => '2026-12', 'changed' => 1]]);
    });

    it('締切の前に開いた月表を締切の後に送ると、明日の品名は書かず、書かなかったと知らせる', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 03:00:00', 'UTC'));
        dailyCutoffTestSave(['2026-12-11' => [$this->slot->id => '遅れた弁当']])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('notice.text', '締切を過ぎた日は保存しませんでした')
            ->assertSessionHas('notice.tone', 'alert');

        expect(dailyCutoffTestName($this->slot, '2026-12-11'))->toBeNull()
            ->and(AuditLog::query()->count())->toBe(0);

        // 戻った月表に知らせを出す
        $this->get(route('kitchen.daily', ['month' => '2026-12']))->assertSee('締切を過ぎた日は保存しませんでした');
    });

    it('締切を過ぎた日に今と同じ値が送られても、書かなかったとは知らせない', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 03:00:00', 'UTC'));
        DailyMenu::factory()->forItem($this->slot)->create(['service_date' => '2026-12-11', 'name' => '明日の弁当']);
        $other = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id, 'name' => '日替わり B']);

        dailyCutoffTestSave([
            // 品名の無い枠に空を送るのも、今と同じ
            '2026-12-11' => [$this->slot->id => '明日の弁当', $other->id => ''],
            '2026-12-12' => [$this->slot->id => 'あさっての弁当'],
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('notice.text', '保存しました')
            ->assertSessionHas('notice.tone', 'ok');

        expect(dailyCutoffTestName($this->slot, '2026-12-12'))->toBe('あさっての弁当');
    });
});
