<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Time\JstDate;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
use App\Models\Scopes\KitchenScope;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| 1 日の画面（設計書 §6-2 K-9・§13-2・D-63）を、オーナーの組の HTTP で確かめる。
| 店 A（月〜金だけ営業）のオーナーでログインする。店 B の行は変わらないことも見る。
| 今日は JST の 2026-11-10（火・UTC では 11-09 の 15:30）。12-04 は金曜・12-05 は土曜。
| 注文のある日は ClosuresWithOrdersTest で見る。
*/

/**
 * その店の例外の行（[日付, 営業するか] の一覧・日付の順）。
 *
 * @return list<array{0: string, 1: bool}>
 */
function shopDayRows(Kitchen $kitchen): array
{
    return KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)
        ->where('kitchen_id', $kitchen->id)->orderBy('date')->get()
        ->map(fn (KitchenClosure $row): array => [JstDate::dateOf($row->date), $row->is_open])
        ->values()->all();
}

/**
 * 監査の行の [操作, 人の種類, 人の id, 対象の種類, 対象の id, metadata] の一覧（id の順）。
 *
 * @return list<array{0: string, 1: ActorType, 2: int|null, 3: string|null, 4: string|null, 5: array<string, mixed>|null}>
 */
function shopDayAudits(): array
{
    return AuditLog::query()->orderBy('id')->get()
        ->map(fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->actor_id, $log->target_type, $log->target_id, $log->metadata])
        ->all();
}

function shopDayDom(string $date): HTMLDocument
{
    return HTMLDocument::createFromString((string) test()->get('/kitchen/shop/days/'.$date)->assertStatus(200)->getContent(), LIBXML_NOERROR);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 15:30:00', 'UTC'));
    $this->kitchen = Kitchen::factory()->create([
        'name' => 'おんたけ弁当',
        'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits(),
    ]);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->otherKitchen = Kitchen::factory()->create();
    $this->actingAs($this->owner, 'kitchen');
});

describe('画面', function (): void {
    it('見出しにその日、祝日の名前、毎週の決まり、営業するの切り替えを出し、道の「お店」はその月のお店へ戻る', function (): void {
        $response = $this->get('/kitchen/shop/days/2026-11-23')->assertStatus(200);
        $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        $toggle = $dom->querySelector('form[action="'.route('kitchen.shop.day.update', ['date' => '2026-11-23']).'"] input[type="checkbox"][name="open"]');

        $response->assertSee('11月23日（月）')->assertSee('勤労感謝の日')->assertSee('おんたけ弁当');
        expect(trim((string) $dom->querySelector('h1')?->textContent))->toBe('11月23日（月）')
            ->and(preg_replace('/\s+/u', '', (string) $dom->querySelector('.list')?->textContent))->toBe('勤労感謝の日毎週の決まり営業')
            ->and($toggle?->hasAttribute('checked'))->toBeTrue()
            ->and($toggle?->getAttribute('aria-label'))->toBe('11月23日（月）に営業する')
            ->and(trim((string) $dom->querySelector('.crumbs a[href="'.route('kitchen.shop', ['month' => '2026-11']).'"]')?->textContent))->toBe('お店')
            ->and(trim((string) $dom->querySelector('.crumbs [aria-current="page"]')?->textContent))->toBe('11月23日（月）')
            ->and($dom->querySelector('a.back'))->toBeNull();
    });

    it('ほかの店の臨時休業の行は見ず、自分の店の営業の日は切り替えが入ったまま', function (): void {
        // ほかの店の臨時休業の行は見ない
        KitchenClosure::factory()->create(['kitchen_id' => $this->otherKitchen->id, 'date' => '2026-12-04']);

        expect(shopDayDom('2026-12-04')->querySelector('input[type="checkbox"][name="open"]')?->hasAttribute('checked'))->toBeTrue();
    });

    it('過ぎた日は、見るのも送るのも 404 で、行も監査も書かない', function (string $date): void {
        $this->get('/kitchen/shop/days/'.$date)->assertStatus(404);
        $this->post('/kitchen/shop/days/'.$date, ['open' => '0'])->assertStatus(404);

        expect(shopDayRows($this->kitchen))->toBe([])
            ->and(shopDayAudits())->toBe([]);
    })->with([
        '昨日（JST）' => ['2026-11-09'],
    ]);
});

describe('切り替え', function (): void {
    it('営業の日を休みにして監査を 1 行書き、同じ日の画面へ知らせと取り消すを付けて戻す', function (): void {
        $this->post('/kitchen/shop/days/2026-12-04', ['open' => '0'])
            ->assertRedirect(route('kitchen.shop.day', ['date' => '2026-12-04']))
            ->assertSessionHas('notice', [
                'for' => 'day',
                'text' => '12月4日を休みにしました',
                'undo' => route('kitchen.shop.day.update', ['date' => '2026-12-04', 'open' => 1]),
                'tone' => 'quiet',
            ]);

        $row = KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->sole();
        expect($row->kitchen_id)->toBe($this->kitchen->id)
            ->and(shopDayRows($this->kitchen))->toBe([['2026-12-04', false]])
            ->and(shopDayAudits())->toEqual([
                ['kitchen.day_closed', ActorType::KitchenOwner, $this->owner->id, 'kitchen_closure', (string) $row->id, ['detail' => ['date' => '2026-12-04', 'open' => false]]],
            ]);

        // 戻った画面に知らせと取り消すを出し、切り替えは外れている
        $dom = shopDayDom('2026-12-04');
        expect(trim((string) $dom->querySelector('.toast > .grow')?->textContent))->toBe('12月4日を休みにしました')
            ->and($dom->querySelector('.toast form[action="'.route('kitchen.shop.day.update', ['date' => '2026-12-04', 'open' => 1]).'"]'))->not->toBeNull()
            ->and($dom->querySelector('input[type="checkbox"][name="open"]')?->hasAttribute('checked'))->toBeFalse();
    });

    it('臨時休業の日を営業にすると、毎週の決まりと同じになるので行を消し、監査を 1 行書く', function (): void {
        $row = KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-04']);

        $this->post('/kitchen/shop/days/2026-12-04', ['open' => '1'])
            ->assertRedirect(route('kitchen.shop.day', ['date' => '2026-12-04']))
            ->assertSessionHas('notice', [
                'for' => 'day',
                'text' => '12月4日を営業日にしました',
                'undo' => route('kitchen.shop.day.update', ['date' => '2026-12-04', 'open' => 0]),
                'tone' => 'ok',
            ]);

        expect(shopDayRows($this->kitchen))->toBe([])
            ->and(shopDayAudits())->toEqual([
                ['kitchen.day_exception_removed', ActorType::KitchenOwner, $this->owner->id, 'kitchen_closure', (string) $row->id, ['detail' => ['date' => '2026-12-04', 'open' => true]]],
            ]);
    });

    it('毎週は休みの土曜を営業にすると営業の行を入れ、休みに戻すと行を消す', function (): void {
        $this->post('/kitchen/shop/days/2026-12-05', ['open' => '1'])
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '12月5日を営業日にしました'
                && $notice['undo'] === route('kitchen.shop.day.update', ['date' => '2026-12-05', 'open' => 0]));

        $row = KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->sole();
        expect(shopDayRows($this->kitchen))->toBe([['2026-12-05', true]]);

        // 取り消すの URL で前の形に戻せる
        $this->post(route('kitchen.shop.day.update', ['date' => '2026-12-05', 'open' => 0]))
            ->assertRedirect(route('kitchen.shop.day', ['date' => '2026-12-05']))
            ->assertSessionHas('notice.text', '12月5日を休みにしました');

        expect(shopDayRows($this->kitchen))->toBe([])
            ->and(shopDayAudits())->toEqual([
                ['kitchen.day_opened', ActorType::KitchenOwner, $this->owner->id, 'kitchen_closure', (string) $row->id, ['detail' => ['date' => '2026-12-05', 'open' => true]]],
                ['kitchen.day_exception_removed', ActorType::KitchenOwner, $this->owner->id, 'kitchen_closure', (string) $row->id, ['detail' => ['date' => '2026-12-05', 'open' => false]]],
            ]);
    });

    it('ほかの店の同じ日の行は見ず、変えない', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->otherKitchen->id, 'date' => '2026-12-04']);
        KitchenClosure::factory()->create(['kitchen_id' => $this->otherKitchen->id, 'date' => '2026-12-03']);
        KitchenClosure::factory()->open()->create(['kitchen_id' => $this->otherKitchen->id, 'date' => '2026-12-05']);

        $this->post('/kitchen/shop/days/2026-12-04', ['open' => '0']);
        // 12-03（木）は営業のまま、12-05（土）は休みのまま。ほかの店の行を見て変えたことにしない
        $this->post('/kitchen/shop/days/2026-12-03', ['open' => '1'])
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['undo'] === null);
        $this->post('/kitchen/shop/days/2026-12-05', ['open' => '0'])
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['undo'] === null);

        expect(shopDayRows($this->kitchen))->toBe([['2026-12-04', false]])
            ->and(shopDayRows($this->otherKitchen))->toBe([['2026-12-03', false], ['2026-12-04', false], ['2026-12-05', true]])
            ->and(array_column(shopDayAudits(), 0))->toBe(['kitchen.day_closed']);
    });

    it('営業するかの値が 0 と 1 のほかなら 422 で断る', function (array $input): void {
        $this->post('/kitchen/shop/days/2026-12-04', $input)->assertStatus(422);

        expect(shopDayRows($this->kitchen))->toBe([])
            ->and(shopDayAudits())->toBe([]);
    })->with([
        '2' => [['open' => '2']],
    ]);
});
