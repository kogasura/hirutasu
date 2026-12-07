<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenClosure;
use App\Models\MenuItem;
use App\Models\Scopes\KitchenScope;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeGateway;

uses(RefreshDatabase::class);

/*
| 臨時営業の日（毎週は休みの曜日を、この日だけ営業する・設計書 D-63）の注文の作成を、POST /g/{token} で確かめる。
| 店は月〜金（既定の 31）。今は JST の 2026-12-02（水）10:28。12/5 は土曜で、臨時営業にする。
| 臨時休業の日を断ることは OrderCreateTest.php で見る。ロックの順は tests/Concurrency/OrderPlacementLockTest.php で見る。
*/

/**
 * 掲載中の店・現場・QR・今効く売り手の版・品目と、12/5（土）の臨時営業の行を置く。
 *
 * @return array{token: string, kitchen: Kitchen, site: Site, item: MenuItem}
 */
function orderDayExceptionSeed(): array
{
    $kitchen = Kitchen::factory()->create([
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create();
    $token = Tokens::generate();
    SiteQr::factory()->create([
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'token_hash' => app(Tokens::class)->hash($token),
    ]);
    Seller::factory()->create(['valid_from' => now()->subDay()]);
    KitchenClosure::factory()->open()->create(['kitchen_id' => $kitchen->id, 'date' => '2026-12-05']);

    return ['token' => $token, 'kitchen' => $kitchen, 'site' => $site, 'item' => MenuItem::factory()->create(['kitchen_id' => $kitchen->id])];
}

/**
 * 12/5 のメニューから「決済へ」を押す。
 *
 * @param  array{token: string, kitchen: Kitchen, site: Site, item: MenuItem}  $seed
 */
function orderDayExceptionPost(array $seed): TestResponse
{
    return test()->from('/g/'.$seed['token'].'?date=2026-12-05')->post('/g/'.$seed['token'], [
        'service_date' => '2026-12-05',
        'qty' => [$seed['item']->id => '1'],
        'consent_version' => config()->string('hirutasu.consent.guest_notice_version'),
    ]);
}

/**
 * tx1 の最初の文（お弁当の日の行の FOR UPDATE）の直後に、臨時営業の行を消す（休みに戻す tx が先に確定した形）。
 *
 * @param  array{token: string, kitchen: Kitchen, site: Site, item: MenuItem}  $seed
 */
function orderDayExceptionRemoveInTx1(array $seed): void
{
    $done = false;

    DB::listen(function (QueryExecuted $query) use ($seed, &$done): void {
        $sql = strtolower($query->sql);

        if ($done || ! str_contains($sql, 'service_days') || ! str_contains($sql, 'for update')) {
            return;
        }

        $done = true;
        KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->where('kitchen_id', $seed['kitchen']->id)->delete();
    });
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 01:28:00', 'UTC'));
    $this->stripe = FakeStripeGateway::install();
});

it('臨時営業の土曜は受け付け、その日のお弁当の日の行と PENDING の注文を作って決済画面へ移す', function (): void {
    $seed = orderDayExceptionSeed();

    orderDayExceptionPost($seed)->assertStatus(303);

    $day = DB::table('service_days')->where('kitchen_id', $seed['kitchen']->id)->sole();
    $order = DB::table('orders')->where('kitchen_id', $seed['kitchen']->id)->sole();

    expect($day->service_date)->toBe('2026-12-05')
        ->and($order->service_day_id)->toBe($day->id)
        ->and($order->status)->toBe('PENDING');
    $this->stripe->assertCalled('createCheckoutSession');
    expect($this->stripe->calls('createCheckoutSession')[0]['metadata']['service_date'] ?? null)->toBe('2026-12-05');
});

it('臨時営業と見た後、行を握った時に臨時営業の行が消えていたら断り、注文を作らない', function (): void {
    $seed = orderDayExceptionSeed();
    orderDayExceptionRemoveInTx1($seed);

    orderDayExceptionPost($seed)
        ->assertRedirect('/g/'.$seed['token'].'?date=2026-12-05')
        ->assertSessionHas('orderRefused', '12/5（土）の注文は受け付けていません。お金は動いていません');

    expect(DB::table('orders')->count())->toBe(0);
    $this->stripe->assertNothingCalled();
});

it('臨時営業の行が消えていても、その日に PAID の注文があれば受け付ける（D-45）', function (): void {
    $seed = orderDayExceptionSeed();
    $dayId = DB::table('service_days')->insertGetId([
        'kitchen_id' => $seed['kitchen']->id,
        'service_date' => '2026-12-05',
        'cutoff_at' => '2026-12-04 03:00:00.000000',
        'created_at' => '2026-12-01 00:00:00.000000',
        'updated_at' => '2026-12-01 00:00:00.000000',
    ]);
    DB::table('orders')->insert([
        'service_day_id' => $dayId,
        'site_id' => $seed['site']->id,
        'kitchen_id' => $seed['kitchen']->id,
        'status' => 'PAID',
        'receipt_no' => 1,
        'paid_at' => '2026-12-01 01:00:00.000000',
        'hold_expires_at' => '2026-12-01 01:10:00.000000',
        'livemode' => false,
        'amount' => 600,
        'site_name_snapshot' => $seed['site']->name,
        'site_prefecture_snapshot' => $seed['site']->prefecture,
        'site_address_snapshot' => $seed['site']->address,
        'seller_id' => Seller::query()->firstOrFail()->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'access_token_hash' => hash('sha256', 'order-day-exception-paid'),
        'notice_consent_version' => '2026-11-01',
        'created_at' => '2026-12-01 01:00:00.000000',
        'updated_at' => '2026-12-01 01:00:00.000000',
    ]);
    orderDayExceptionRemoveInTx1($seed);

    orderDayExceptionPost($seed)->assertStatus(303);

    expect(DB::table('orders')->where('service_day_id', $dayId)->where('status', 'PENDING')->count())->toBe(1);
    $this->stripe->assertCalled('createCheckoutSession');
});
