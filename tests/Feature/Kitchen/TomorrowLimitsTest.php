<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Menu\DailyLimit;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Scopes\KitchenScope;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/*
| 「明日」の画面の品目ごとの 1 日の上限（設計書 §6-2 K-10・D-65・計画 docs/plan/menu-daily-limit.md の L-6〜L-8）を、オーナーの組の HTTP で確かめる。
| まとめての保存（POST /kitchen/tomorrow/limits・PRG）・監査・範囲の外を断る・ほかの店の品目を変えない・画面の欄。
| 今は JST の 2026-12-03（木）10:00。店 A（掲載中・月〜金に営業）のオーナーでログインする。次のお弁当の日は 12/4（金）。
| 未ログイン・CSRF・店の id を受けないことは Guard（RouteCoverage・CrossKitchen）が見る。
*/

/**
 * 品目の id → 上限（scope を外して引く）。
 *
 * @param  list<MenuItem>  $items
 * @return array<int, int|null>
 */
function tomorrowLimitsOf(array $items): array
{
    $ids = array_map(fn (MenuItem $item): int => $item->id, $items);

    return MenuItem::query()->withoutGlobalScope(KitchenScope::class)->whereIn('id', $ids)
        ->orderBy('id')->pluck('daily_limit', 'id')->all();
}

/**
 * その店の 12/4 のお弁当の日に、PAID の注文を 1 件足す。明細は [品目, 数] の一覧。
 *
 * @param  list<array{0: MenuItem, 1: int}>  $lines
 */
function tomorrowLimitsPaidOrder(Kitchen $kitchen, array $lines): void
{
    $dayId = DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => '2026-12-04',
        'cutoff_at' => '2026-12-03 03:00:00.000000',
        'created_at' => '2026-12-01 00:00:00.000000',
        'updated_at' => '2026-12-01 00:00:00.000000',
    ]);
    $site = Site::factory()->create();
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);

    $orderId = DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => 'PAID',
        'receipt_no' => 1,
        'paid_at' => '2026-12-02 01:00:00.000000',
        'hold_expires_at' => '2026-12-02 01:10:00.000000',
        'livemode' => false,
        'amount' => 1300,
        'site_name_snapshot' => $site->name,
        'site_prefecture_snapshot' => $site->prefecture,
        'site_address_snapshot' => $site->address,
        'seller_id' => Seller::factory()->create()->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'access_token_hash' => hash('sha256', Str::random(16)),
        'notice_consent_version' => '2026-11-01',
        'created_at' => '2026-12-02 01:00:00.000000',
        'updated_at' => '2026-12-02 01:00:00.000000',
    ]);

    foreach ($lines as [$item, $quantity]) {
        DB::table('order_lines')->insert([
            'order_id' => $orderId,
            'menu_item_id' => $item->id,
            'name' => $item->name,
            'unit_price' => 650,
            'sale_price' => 650,
            'tax_category' => 'REDUCED',
            'tax_rate' => 8,
            'quantity' => $quantity,
            'created_at' => '2026-12-02 01:00:00.000000',
        ]);
    }
}

/**
 * 明日の画面の上限の行ごとの [品名, 休み中か, いまの数の字（無ければ null）, 欄の値（無ければ null）]（上から）。
 *
 * @return list<array{0: string, 1: bool, 2: string|null, 3: string|null}>
 */
function tomorrowLimitsRows(HTMLDocument $dom): array
{
    $rows = [];

    foreach ($dom->querySelectorAll('[data-limits] [data-limit-row]') as $li) {
        $count = $li->querySelector('[data-limit-count]');
        $rows[] = [
            trim((string) $li->querySelector('label')?->firstChild?->textContent),
            $li->querySelector('.menu-tag') !== null,
            $count === null ? null : trim((string) $count->textContent),
            $li->querySelector('input')?->getAttribute('value'),
        ];
    }

    return $rows;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 01:00:00', 'UTC'));
    $this->kitchen = Kitchen::factory()->create([
        'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits(),
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'),
    ]);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->a = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => '唐揚げ弁当', 'sort_order' => 1]);
    $this->b = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => '焼き鮭弁当', 'sort_order' => 2]);
    $this->b->forceFill(['daily_limit' => 5])->save();
    $this->c = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => '朴葉みそ弁当', 'sort_order' => 3]);
    $this->c->forceFill(['daily_limit' => 10])->save();

    $this->otherKitchen = Kitchen::factory()->create();
    $this->otherItem = MenuItem::factory()->create(['kitchen_id' => $this->otherKitchen->id, 'name' => 'よその幕の内弁当']);

    $this->actingAs($this->owner, 'kitchen');
});

it('まとめて保存し（数・空で上限なし・0）、変わった品目だけを監査に 1 行書いて、知らせを付けて明日へ戻す。押し直しは何も書かない', function (): void {
    // 全角の数字は半角に直す（上の境の DailyLimit::MAX は通る）。c は同じ値なので変わらない
    $input = ['limits' => [$this->a->id => mb_convert_kana((string) DailyLimit::MAX, 'N', 'UTF-8'), $this->b->id => '', $this->c->id => '10']];

    $this->post(route('kitchen.tomorrow.limits'), $input)
        ->assertRedirect(route('kitchen.tomorrow'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('notice', ['for' => 'limits', 'text' => '保存しました', 'undo' => null, 'tone' => 'ok']);

    expect(tomorrowLimitsOf([$this->a, $this->b, $this->c]))->toBe([$this->a->id => DailyLimit::MAX, $this->b->id => null, $this->c->id => 10]);

    // JSON の列はキーを並べ替えるので、順を見ない
    expect(AuditLog::query()->get()->map(fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->actor_id, $log->target_type, $log->target_id, $log->metadata])->all())
        ->toEqual([
            ['menu_item.daily_limits_changed', ActorType::KitchenOwner, $this->owner->id, 'kitchen', (string) $this->kitchen->id, ['detail' => [$this->a->id => DailyLimit::MAX, $this->b->id => null]]],
        ]);

    // 0 は売り切れとして入る。押し直し（同じ値）は書かず、監査も足さない
    $this->post(route('kitchen.tomorrow.limits'), ['limits' => [$this->a->id => '0']])->assertRedirect(route('kitchen.tomorrow'));
    $this->post(route('kitchen.tomorrow.limits'), ['limits' => [$this->a->id => '0']])->assertRedirect(route('kitchen.tomorrow'));

    expect(tomorrowLimitsOf([$this->a]))->toBe([$this->a->id => 0])
        ->and(AuditLog::query()->count())->toBe(2)
        ->and(AuditLog::query()->latest('id')->firstOrFail()->metadata)->toEqual(['detail' => [$this->a->id => 0]]);
});

it('上限が :dataset なら戻して品名つきの文を欄の下に出し、最初の誤りの欄にだけ autofocus を付け、どの品目も変えない', function (string $value): void {
    $dom = HTMLDocument::createFromString((string) $this->from(route('kitchen.tomorrow'))->followingRedirects()
        ->post(route('kitchen.tomorrow.limits'), ['limits' => [$this->a->id => '3', $this->b->id => $value, $this->c->id => $value]])
        ->assertOk()->getContent(), LIBXML_NOERROR);

    expect(trim((string) $dom->querySelector('#f-limits-'.$this->b->id.'-err')?->textContent))->toBe('＊焼き鮭弁当の上限は 0〜'.DailyLimit::MAX.' の整数で入れてください')
        ->and($dom->querySelector('#f-limits-'.$this->b->id)?->getAttribute('aria-invalid'))->toBe('true')
        // 打った値を戻す
        ->and($dom->querySelector('#f-limits-'.$this->b->id)?->getAttribute('value'))->toBe($value)
        ->and(array_map(fn ($input): bool => $input->hasAttribute('autofocus'), iterator_to_array($dom->querySelectorAll('[data-limits] input[name^="limits["]'))))->toBe([false, true, false])
        ->and(tomorrowLimitsOf([$this->a, $this->b, $this->c]))->toBe([$this->a->id => null, $this->b->id => 5, $this->c->id => 10])
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    'MAX＋1（上の外）' => [(string) (DailyLimit::MAX + 1)],
    '小数' => ['1.5'],
]);

it('ほかの店の品目の id を送っても、その品目は変えず、監査にも書かない', function (): void {
    $this->post(route('kitchen.tomorrow.limits'), ['limits' => [$this->otherItem->id => '0', $this->a->id => '3']])
        ->assertRedirect(route('kitchen.tomorrow'));

    expect(tomorrowLimitsOf([$this->a, $this->otherItem]))->toBe([$this->a->id => 3, $this->otherItem->id => null])
        ->and(AuditLog::query()->sole()->metadata)->toEqual(['detail' => [$this->a->id => 3]]);
});

it('消していない品目を全部（休みも）並び順で、いまの数（次のお弁当の日の PAID）と上限の欄を出す。次のお弁当の日が無い店も欄を出す', function (): void {
    $this->b->forceFill(['is_resting' => true])->save();
    MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => '消した弁当', 'sort_order' => 0])->delete();
    tomorrowLimitsPaidOrder($this->kitchen, [[$this->a, 2], [$this->c, 1]]);
    tomorrowLimitsPaidOrder($this->otherKitchen, [[$this->otherItem, 9]]);

    $dom = HTMLDocument::createFromString((string) $this->get(route('kitchen.tomorrow'))->assertOk()->getContent(), LIBXML_NOERROR);

    expect(tomorrowLimitsRows($dom))->toBe([
        ['唐揚げ弁当', false, 'いまの数 2食', null],
        ['焼き鮭弁当', true, 'いまの数 0食', '5'],
        ['朴葉みそ弁当', false, 'いまの数 1食', '10'],
    ])
        ->and($dom->querySelector('[data-limits]')?->getAttribute('action'))->toBe(route('kitchen.tomorrow.limits'));

    // 始める前の店（次のお弁当の日が無い）でも、品目があれば欄を出す（いまの数は出さない）
    $draft = Kitchen::factory()->create();
    $draftItem = MenuItem::factory()->create(['kitchen_id' => $draft->id, 'name' => '山菜弁当']);
    $draftItem->forceFill(['daily_limit' => 0])->save();
    $this->actingAs(KitchenAccount::factory()->create(['kitchen_id' => $draft->id]), 'kitchen');

    $draftDom = HTMLDocument::createFromString((string) $this->get(route('kitchen.tomorrow'))->assertOk()->getContent(), LIBXML_NOERROR);

    expect($draftDom->querySelector('[data-next]'))->toBeNull()
        ->and(tomorrowLimitsRows($draftDom))->toBe([['山菜弁当', false, null, '0']]);
});
