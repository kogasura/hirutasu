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
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeStripeGateway;
use Tests\Support\SecondConnection;
use Tests\TestCase;

// SchemaLockSmokeTest と同じ形（uses・afterEach）で片付ける（設計書 §16-4）。
uses(TestCase::class, DatabaseTruncation::class);

/*
| 品目ごとの 1 日の上限（D-65・計画 docs/plan/menu-daily-limit.md の L-4）を、注文の作成が重なっても超えないこと。
| 数えるのは tx1 でお弁当の日の行を FOR UPDATE で握った後（作成が日の行で一列に並ぶ・§12-1）。
| 1 本目が tx の前の見極め（ロックを取らない読み）を済ませた直後に、2 本目が同じ順（日の行 → 注文と明細）で同じ品目を頼んで確定する。
| 1 本目は tx1 で 2 本目の分を数え、残りより多いので断る。
| 2 本の tx は重ねない。日の行のロックの後に数えることは SQL の並びで見る（ロックで待たされる形は OrderPlacementLockTest が見ている）。
| 今は JST の 2026-12-02（水）10:28。12/3（木）のお弁当を頼む。
*/

afterEach(function (): void {
    SecondConnection::close();

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    $this->truncateTablesForAllConnections();
});

it('tx の前の見極めの後に 2 本目が同じ品目の注文を確定したら、1 本目は日の行を握った後に数えて断り、上限を超えない', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 01:28:00', 'UTC'));
    $stripe = FakeStripeGateway::install();
    $kitchen = Kitchen::factory()->create([
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create();
    $token = Tokens::generate();
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id, 'token_hash' => app(Tokens::class)->hash($token)]);
    $seller = Seller::factory()->create(['valid_from' => now()->subDay()]);
    $item = MenuItem::factory()->create(['kitchen_id' => $kitchen->id, 'name' => '唐揚げ弁当', 'unit_price' => 600, 'daily_limit' => 3]);
    $dayId = DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => '2026-12-03',
        'cutoff_at' => '2026-12-02 03:00:00.000000',
        'created_at' => '2026-12-01 00:00:00.000000',
        'updated_at' => '2026-12-01 00:00:00.000000',
    ]);
    $second = SecondConnection::open();
    $done = false;
    $sqls = [];

    // 1 本目が tx の外で品目を読んだ直後（日の行を握る前）に、2 本目が 2 個の注文を作って確定する（期限の中の PENDING）
    DB::listen(function (QueryExecuted $query) use ($second, $kitchen, $site, $seller, $item, $dayId, &$done, &$sqls): void {
        if ($query->connectionName === SecondConnection::NAME) {
            return;
        }

        $sqls[] = strtolower($query->sql);

        if ($done || DB::transactionLevel() > 0 || ! str_contains($query->sql, 'from `menu_items`')) {
            return;
        }

        $done = true;
        $second->transaction(function (Connection $connection) use ($kitchen, $site, $seller, $item, $dayId): void {
            $connection->table('service_days')->where('id', $dayId)->lockForUpdate()->value('id');
            $orderId = $connection->table('orders')->insertGetId([
                'service_day_id' => $dayId,
                'site_id' => $site->id,
                'kitchen_id' => $kitchen->id,
                'status' => 'PENDING',
                'hold_expires_at' => '2026-12-02 01:38:00.000000',
                'livemode' => false,
                'amount' => 1200,
                'site_name_snapshot' => $site->name,
                'site_prefecture_snapshot' => $site->prefecture,
                'site_address_snapshot' => $site->address,
                'seller_id' => $seller->id,
                'stripe_account_id' => 'acct_fake_for_tests',
                'access_token_hash' => hash('sha256', 'second'),
                'notice_consent_version' => config()->string('hirutasu.consent.guest_notice_version'),
                'created_at' => '2026-12-02 01:28:00.000000',
                'updated_at' => '2026-12-02 01:28:00.000000',
            ]);
            $connection->table('order_lines')->insert([
                'order_id' => $orderId,
                'menu_item_id' => $item->id,
                'name' => $item->name,
                'unit_price' => 600,
                'sale_price' => 600,
                'tax_category' => 'REDUCED',
                'tax_rate' => 8,
                'quantity' => 2,
                'created_at' => '2026-12-02 01:28:00.000000',
            ]);
        });
    });

    test()->post('/g/'.$token, [
        'service_date' => '2026-12-03',
        'qty' => [$item->id => '2'],
        'consent_version' => config()->string('hirutasu.consent.guest_notice_version'),
    ])->assertRedirect(route('public.guest.menu', ['token' => $token, 'date' => '2026-12-03']))
        ->assertSessionHas('orderRefused', '唐揚げ弁当は残り 1 個です。お金は動いていません');

    $lock = array_search(true, array_map(fn (string $sql): bool => str_contains($sql, 'service_days') && str_contains($sql, 'for update'), $sqls), true);
    $count = array_search(true, array_map(fn (string $sql): bool => str_contains($sql, 'from `order_lines`'), $sqls), true);

    expect($done)->toBeTrue()
        // 数えは日の行を握った後
        ->and($lock)->toBeInt()
        ->and($count)->toBeInt()
        ->and($count)->toBeGreaterThan($lock)
        // 2 本目の 1 つだけ。上限 3 に対して 2 個
        ->and(DB::table('orders')->count())->toBe(1)
        ->and((int) DB::table('order_lines')->where('menu_item_id', $item->id)->sum('quantity'))->toBe(2);
    $stripe->assertNothingCalled();
});
