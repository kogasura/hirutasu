<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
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
| 「明日」の画面の「品目ごと」の行（設計書 §13-2・K-10・D-65・計画 menu-limit-edit の E-10・E-11）を、オーナーの組の HTTP で確かめる。
| 品名・休みの札・上限と残り（作業員の画面と同じ数え: PAID と期限の中の PENDING）・いまの数（PAID）・「上限を直す」のリンク・まとめての保存の口が無いこと。
| 今は JST の 2026-12-03（木）10:00（UTC 01:00）。店（掲載中・月〜金に営業）のオーナーでログインする。次のお弁当の日は 12/4（金）。
| ほかの店の注文を数えないことと店の id を受けないことは、DayCountsTest と Guard（CrossKitchen・RouteCoverage）が見る。
*/

/**
 * その店の 12/4 にお弁当の日（無ければ作る）と、status の注文を 1 件足す。明細は [品目, 数] の一覧。hold_expires_at は決済画面の期限（UTC）。
 *
 * @param  list<array{0: MenuItem, 1: int}>  $lines
 */
function tomorrowItemsOrder(Kitchen $kitchen, string $status, string $holdExpiresAt, array $lines): void
{
    $dayId = DB::table('service_days')->where('kitchen_id', $kitchen->id)->where('service_date', '2026-12-04')->value('id');

    if (! is_int($dayId)) {
        $dayId = DB::table('service_days')->insertGetId([
            'kitchen_id' => $kitchen->id,
            'service_date' => '2026-12-04',
            'cutoff_at' => '2026-12-03 03:00:00.000000',
            'created_at' => '2026-12-01 00:00:00.000000',
            'updated_at' => '2026-12-01 00:00:00.000000',
        ]);
    }

    $site = Site::factory()->create();
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    $paid = $status === 'PAID';

    $orderId = DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => $status,
        // PAID は受取番号を持つ（CHECK）
        'receipt_no' => $paid ? ((int) DB::table('orders')->where('service_day_id', $dayId)->max('receipt_no')) + 1 : null,
        'paid_at' => $paid ? '2026-12-02 01:00:00.000000' : null,
        'hold_expires_at' => $holdExpiresAt,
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
 * 明日の画面の品目ごとの行の [品名, 休み中か, 上限の字（無ければ null）, 太字の字（無ければ null）, いまの数の字（無ければ null）]（上から）。
 *
 * @return list<array{0: string, 1: bool, 2: string|null, 3: string|null, 4: string|null}>
 */
function tomorrowItemsRows(HTMLDocument $dom): array
{
    $rows = [];

    foreach ($dom->querySelectorAll('[data-items] [data-item-row]') as $li) {
        $limit = $li->querySelector('[data-item-limit]');
        $bold = $limit?->querySelector('b');
        $count = $li->querySelector('.count');
        $rows[] = [
            trim((string) $li->querySelector('.name')?->textContent),
            $li->querySelector('.menu-tag') !== null,
            $limit === null ? null : trim($limit->textContent),
            $bold === null ? null : trim($bold->textContent),
            $count === null ? null : trim($count->textContent),
        ];
    }

    return $rows;
}

function tomorrowItemsDom(): HTMLDocument
{
    return HTMLDocument::createFromString((string) test()->get(route('kitchen.tomorrow'))->assertOk()->getContent(), LIBXML_NOERROR);
}

/**
 * その店に品目を足す（上限は null で上限なし）。
 */
function tomorrowItemsMenuItem(Kitchen $kitchen, string $name, int $sortOrder, ?int $limit = null, bool $resting = false): MenuItem
{
    $item = MenuItem::factory()->create(['kitchen_id' => $kitchen->id, 'name' => $name, 'sort_order' => $sortOrder]);
    $item->forceFill(['daily_limit' => $limit, 'is_resting' => $resting])->save();

    return $item;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 01:00:00', 'UTC'));
    $this->kitchen = Kitchen::factory()->create([
        'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits(),
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'),
    ]);
    $this->actingAs(KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]), 'kitchen');
});

it('品目ごとに上限と残り（PAID と期限の中の PENDING を数える）・売り切れ・上限なし・いまの数（PAID）を並び順で出し、消した品目の数を末尾に足す', function (): void {
    // 並び順を id の順と変えて、並び順で出すことを見る
    $karaage = tomorrowItemsMenuItem($this->kitchen, '唐揚げ弁当', 5);
    tomorrowItemsMenuItem($this->kitchen, '焼き鮭弁当', 2, limit: 5, resting: true);
    $hoba = tomorrowItemsMenuItem($this->kitchen, '朴葉みそ弁当', 3, limit: 10);
    $sansai = tomorrowItemsMenuItem($this->kitchen, '山菜弁当', 4, limit: 2);
    $gone = tomorrowItemsMenuItem($this->kitchen, '消した弁当', 0);

    tomorrowItemsOrder($this->kitchen, 'PAID', '2026-12-02 01:10:00.000000', [[$karaage, 2], [$hoba, 3], [$sansai, 2], [$gone, 1]]);
    // 期限の中の PENDING は残りから引くが、いまの数には足さない。期限切れの PENDING はどちらにも数えない
    tomorrowItemsOrder($this->kitchen, 'PENDING', '2026-12-03 01:05:00.000000', [[$hoba, 4]]);
    tomorrowItemsOrder($this->kitchen, 'PENDING', '2026-12-03 01:00:00.000000', [[$hoba, 2]]);
    $gone->delete();

    $dom = tomorrowItemsDom();

    expect(tomorrowItemsRows($dom))->toBe([
        ['焼き鮭弁当', true, '上限 5 食・残り 5 食', '残り 5 食', '0食'],
        ['朴葉みそ弁当', false, '上限 10 食・残り 3 食', '残り 3 食', '3食'],
        ['山菜弁当', false, '上限 2 食・売り切れ', '売り切れ', '2食'],
        ['唐揚げ弁当', false, '上限なし', null, '2食'],
        ['消した弁当', false, null, null, '1食'],
    ])
        // 行の数を足すと合計になる
        ->and(trim((string) $dom->querySelector('[data-next-total]')?->textContent))->toBe('8食')
        ->and($dom->querySelector('[data-items-edit]')?->getAttribute('href'))->toBe(route('kitchen.menu'))
        ->and(trim((string) $dom->querySelector('[data-items-edit]')?->textContent))->toBe('上限を直す ›')
        ->and($dom->querySelector('[data-items] input'))->toBeNull();
});

it('お弁当の日の行がまだ無い日は数えた数を 0 にし、次のお弁当の日が無い店は上限の字だけを出す', function (): void {
    tomorrowItemsMenuItem($this->kitchen, '唐揚げ弁当', 1, limit: 10);

    expect(tomorrowItemsRows(tomorrowItemsDom()))->toBe([['唐揚げ弁当', false, '上限 10 食・残り 10 食', '残り 10 食', '0食']]);

    // 始める前の店（次のお弁当の日が無い）
    $draft = Kitchen::factory()->create();
    tomorrowItemsMenuItem($draft, '山菜弁当', 1, limit: 0);
    tomorrowItemsMenuItem($draft, '幕の内弁当', 2);
    $this->actingAs(KitchenAccount::factory()->create(['kitchen_id' => $draft->id]), 'kitchen');

    $dom = tomorrowItemsDom();

    expect($dom->querySelector('[data-next]'))->toBeNull()
        ->and(tomorrowItemsRows($dom))->toBe([
            ['山菜弁当', false, '上限 0 食', null, null],
            ['幕の内弁当', false, '上限なし', null, null],
        ]);
});

it('上限をまとめて保存する口（POST /kitchen/tomorrow/limits）は無い', function (): void {
    $item = tomorrowItemsMenuItem($this->kitchen, '唐揚げ弁当', 1, limit: 10);

    $this->post('/kitchen/tomorrow/limits', ['limits' => [$item->id => '0']])->assertNotFound();

    expect($item->refresh()->daily_limit)->toBe(10);
});
