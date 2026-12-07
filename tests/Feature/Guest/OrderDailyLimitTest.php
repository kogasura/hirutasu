<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeGateway;

uses(RefreshDatabase::class);

/*
| 品目ごとの 1 日の上限（設計書 D-65・§6-5・計画 docs/plan/menu-daily-limit.md の L-2・L-4）を、注文の作成（POST /g/{token}）で確かめる。
| 数えるのは、その日の全部の現場の PAID と、期限の中の PENDING の明細の数。残りより多い品目が 1 つでもあれば全部断る。
| 時刻は 2026-12-02（水）10:28（JST）に止める。12/3（木）のお弁当を頼む。
| 2 本の接続で同時に頼む形は tests/Concurrency/OrderDailyLimitLockTest.php で見る。
*/

/** 見本の場面の今（JST の 2026-12-02 10:28） */
const ORDER_DAILY_LIMIT_NOW = '2026-12-02 01:28:00';

/**
 * 掲載中の店・現場・QR・今効く売り手の版を置く。
 *
 * @return array{token: string, kitchen: Kitchen, site: Site, seller: Seller}
 */
function orderDailyLimitSeed(): array
{
    $kitchen = Kitchen::factory()->create([
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create(['markup' => 0]);
    $token = Tokens::generate();
    SiteQr::factory()->create([
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'token_hash' => app(Tokens::class)->hash($token),
    ]);
    $seller = Seller::factory()->create(['valid_from' => now()->subDay()]);

    return ['token' => $token, 'kitchen' => $kitchen, 'site' => $site, 'seller' => $seller];
}

/**
 * 店の品目を 1 つ作る。
 *
 * @param  array<string, mixed>  $attributes
 */
function orderDailyLimitItem(Kitchen $kitchen, array $attributes = []): MenuItem
{
    return MenuItem::factory()->create(['kitchen_id' => $kitchen->id, 'unit_price' => 600, ...$attributes]);
}

/**
 * その店のお弁当の日の行を作り、id を返す（締切は前日 12:00 JST）。
 */
function orderDailyLimitDay(Kitchen $kitchen, string $date): int
{
    return DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => $date,
        'cutoff_at' => CarbonImmutable::parse($date.' 03:00:00', 'UTC')->subDay()->format('Y-m-d H:i:s.u'),
        'created_at' => '2026-12-01 00:00:00.000000',
        'updated_at' => '2026-12-01 00:00:00.000000',
    ]);
}

/**
 * その日に、別の現場から入った注文（status・期限）と、その品目の明細を DB に直に 1 つ足す。
 *
 * @param  array{token: string, kitchen: Kitchen, site: Site, seller: Seller}  $seed
 */
function orderDailyLimitExisting(array $seed, int $serviceDayId, MenuItem $item, int $quantity, string $status = 'PAID', string $holdExpiresAt = '2026-12-02 01:10:00.000000'): void
{
    $site = Site::factory()->create();
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $seed['kitchen']->id]);
    $orderId = DB::table('orders')->insertGetId([
        'service_day_id' => $serviceDayId,
        'site_id' => $site->id,
        'kitchen_id' => $seed['kitchen']->id,
        'status' => $status,
        'receipt_no' => $status === 'PAID' ? DB::table('orders')->where('service_day_id', $serviceDayId)->count() + 1 : null,
        'paid_at' => $status === 'PAID' ? '2026-12-02 01:00:00.000000' : null,
        'hold_expires_at' => $holdExpiresAt,
        'livemode' => false,
        'amount' => $item->unit_price * $quantity,
        'site_name_snapshot' => $site->name,
        'site_prefecture_snapshot' => $site->prefecture,
        'site_address_snapshot' => $site->address,
        'seller_id' => $seed['seller']->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'access_token_hash' => hash('sha256', Str::random(16)),
        'notice_consent_version' => '2026-11-01',
        'created_at' => '2026-12-02 01:00:00.000000',
        'updated_at' => '2026-12-02 01:00:00.000000',
    ]);
    DB::table('order_lines')->insert([
        'order_id' => $orderId,
        'menu_item_id' => $item->id,
        'name' => $item->name,
        'unit_price' => $item->unit_price,
        'sale_price' => $item->unit_price,
        'tax_category' => 'REDUCED',
        'tax_rate' => 8,
        'quantity' => $quantity,
        'created_at' => '2026-12-02 01:00:00.000000',
    ]);
}

/**
 * メニュー（12/3 を選んだ画面）から「決済へ」を押す。
 *
 * @param  array<int, string>  $qty
 */
function orderDailyLimitPost(string $token, array $qty): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->from('/g/'.$token.'?date=2026-12-03')
        ->post('/g/'.$token, [
            'service_date' => '2026-12-03',
            'qty' => $qty,
            'consent_version' => config()->string('hirutasu.consent.guest_notice_version'),
        ]);
}

/**
 * 断ってメニュー（12/3 を選んだ画面）へ戻し、その文を出し、打った数を残し、注文も明細も足さず、Stripe を呼ばなかったか。
 *
 * @param  array<int, string>  $qty
 * @param  array{orders: int, lines: int}  $before
 */
function orderDailyLimitAssertRefused(TestResponse $response, string $token, string $message, array $qty, array $before): void
{
    $response->assertRedirect(route('public.guest.menu', ['token' => $token, 'date' => '2026-12-03']))
        ->assertSessionHas('orderRefused', $message);

    expect(session()->getOldInput())->toBe(['qty' => $qty])
        ->and(['orders' => DB::table('orders')->count(), 'lines' => DB::table('order_lines')->count()])->toBe($before);
    test()->stripe->assertNothingCalled();
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(ORDER_DAILY_LIMIT_NOW, 'UTC'));
    $this->stripe = FakeStripeGateway::install();
});

it('残りちょうどの数は受け、上限の無い品目と一緒に決済画面へ移す（数えるのは全部の現場の PAID）', function (): void {
    $seed = orderDailyLimitSeed();
    $karaage = orderDailyLimitItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'daily_limit' => 5, 'sort_order' => 0]);
    $tea = orderDailyLimitItem($seed['kitchen'], ['name' => 'お茶', 'unit_price' => 150, 'sort_order' => 1]);
    $dayId = orderDailyLimitDay($seed['kitchen'], '2026-12-03');
    orderDailyLimitExisting($seed, $dayId, $karaage, 2);

    orderDailyLimitPost($seed['token'], [$karaage->id => '3', $tea->id => '20'])->assertStatus(303);

    $this->stripe->assertCalled('createCheckoutSession');
    expect($this->stripe->calls('createCheckoutSession')[0]['lineItems'])->toBe([
        ['name' => '唐揚げ弁当', 'unit_amount' => 600, 'quantity' => 3],
        ['name' => 'お茶', 'unit_amount' => 150, 'quantity' => 20],
    ]);
});

it('残りより多い品目が 1 つでもあれば全部断り、品名と残りを出して打った数を残す（:dataset）', function (int $limit, string $message): void {
    $seed = orderDailyLimitSeed();
    // お茶は id も注文も先で、並び順が後。お茶にも上限があり、頼む数は残りの中
    // （数えは品目ごとで、先に入ったお茶の分だけで止まらない・断るのは並び順で最初に超えた品目）
    $tea = orderDailyLimitItem($seed['kitchen'], ['name' => 'お茶', 'unit_price' => 150, 'daily_limit' => 5, 'sort_order' => 1]);
    $karaage = orderDailyLimitItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'daily_limit' => $limit, 'sort_order' => 0]);
    $dayId = orderDailyLimitDay($seed['kitchen'], '2026-12-03');
    orderDailyLimitExisting($seed, $dayId, $tea, 2);
    orderDailyLimitExisting($seed, $dayId, $karaage, 2);
    $qty = [$karaage->id => '4', $tea->id => '1'];

    orderDailyLimitAssertRefused(orderDailyLimitPost($seed['token'], $qty), $seed['token'], $message, $qty, ['orders' => 2, 'lines' => 2]);
})->with([
    '残りがあれば残りの数' => [5, '唐揚げ弁当は残り 3 個です。お金は動いていません'],
    '上限を下げて数が超えた日は売り切れ' => [1, '唐揚げ弁当は売り切れです。お金は動いていません'],
]);

it('PENDING は期限の中だけ数え、期限の切れた物（片付けの前でも）は数えない（:dataset）', function (string $holdExpiresAt, bool $accepted): void {
    $seed = orderDailyLimitSeed();
    $karaage = orderDailyLimitItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'daily_limit' => 3]);
    $dayId = orderDailyLimitDay($seed['kitchen'], '2026-12-03');
    orderDailyLimitExisting($seed, $dayId, $karaage, 3, 'PENDING', $holdExpiresAt);
    $qty = [$karaage->id => '1'];

    $response = orderDailyLimitPost($seed['token'], $qty);

    if ($accepted) {
        $response->assertStatus(303);
        $this->stripe->assertCalled('createCheckoutSession');
    } else {
        orderDailyLimitAssertRefused($response, $seed['token'], '唐揚げ弁当は売り切れです。お金は動いていません', $qty, ['orders' => 1, 'lines' => 1]);
    }
})->with([
    '期限の中（今より後）は数える' => ['2026-12-02 01:28:00.000001', false],
    '期限ちょうど（今）は切れた物で数えない' => ['2026-12-02 01:28:00.000000', true],
]);

it('別のお弁当の日の注文と、同じ日の CANCELED・EXPIRED の注文は数えない（日ごとに PAID と期限の中の PENDING だけ数える）', function (): void {
    $seed = orderDailyLimitSeed();
    $karaage = orderDailyLimitItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'daily_limit' => 3]);
    orderDailyLimitExisting($seed, orderDailyLimitDay($seed['kitchen'], '2026-12-04'), $karaage, 3);
    $dayId = orderDailyLimitDay($seed['kitchen'], '2026-12-03');
    // 期限は今より後（status だけで外れることを見る）
    orderDailyLimitExisting($seed, $dayId, $karaage, 3, 'CANCELED', '2026-12-02 01:38:00.000000');
    orderDailyLimitExisting($seed, $dayId, $karaage, 3, 'EXPIRED', '2026-12-02 01:38:00.000000');

    orderDailyLimitPost($seed['token'], [$karaage->id => '3'])->assertStatus(303);

    $this->stripe->assertCalled('createCheckoutSession');
});
