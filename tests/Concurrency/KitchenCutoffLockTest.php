<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeStripeGateway;
use Tests\Support\SecondConnection;
use Tests\TestCase;

// SchemaLockSmokeTest と同じ形（uses・afterEach）で片付ける（設計書 §16-4）。
uses(TestCase::class, DatabaseTruncation::class);

/*
| 締切の保存（D-67・計画 docs/plan/shop-cutoff.md の C-4）と、同じ日の最初の注文（お弁当の日の行を作る・OrderPlacement）が重なる順。
| 注文は要求の頭で店を読み、受付中かをその店の決まりで見る。その後、行を作る前に 2 本目が締切を保存して確定する
| （店の 2 列を直す。その日の行はまだ無いので、保存が焼き直す行は無い）。
| 行を作る文は、店の行を FOR SHARE で読み直した決まりで締切を焼き込むので、保存の後に前の決まり（前日 12:00）の行を残さない。
| 保存が確定する前に読み直すと待つこと（ロックの向き）は、保存の tx が店の行 → お弁当の日の行の順に握ることと合わせて KitchenCutoff の注釈に書いた。
| 保存の tx は、お弁当の日の行を FOR UPDATE で握ってから注文を数える。2 本目（注文を作る側の役）が注文のある日の行を握る間、
| 保存は 1205 で止まり、何も書かない（握らずに数えると、その後に確定する PENDING を見落とす）。
| 今は JST の 2026-12-02（水）10:28。12/3（木）のお弁当を頼む。前日 12:00 から当日 9:00 に変える。
*/

afterEach(function (): void {
    SecondConnection::close();

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    $this->truncateTablesForAllConnections();
});

it('要求の頭で店を読んだ後、行を作る前に締切の保存が確定したら、行は新しい決まりの締切で作る', function (): void {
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
    Seller::factory()->create(['valid_from' => now()->subDay()]);
    $item = MenuItem::factory()->create(['kitchen_id' => $kitchen->id]);
    $second = SecondConnection::open();
    $saved = false;

    // 注文が tx の外で品目を読んだ直後（受付中の見極めの後・行を作る前）に、2 本目が締切を当日 9:00 に保存して確定する
    DB::listen(function (QueryExecuted $query) use ($second, $kitchen, &$saved): void {
        if ($saved || $query->connectionName === SecondConnection::NAME
            || DB::transactionLevel() > 0 || ! str_contains($query->sql, 'from `menu_items`')) {
            return;
        }

        $saved = true;
        $second->table('kitchens')->where('id', $kitchen->id)->update(['cutoff_days_before' => 0, 'cutoff_minute' => 540]);
    });

    test()->post('/g/'.$token, [
        'service_date' => '2026-12-03',
        'qty' => [$item->id => '1'],
        'consent_version' => config()->string('hirutasu.consent.guest_notice_version'),
    ])->assertStatus(303);

    expect($saved)->toBeTrue()
        // 当日 9:00（JST）＝ UTC の 12/3 0:00。前の決まりなら 12/2 3:00
        ->and(DB::table('service_days')->where('kitchen_id', $kitchen->id)->sole()->cutoff_at)->toBe('2026-12-03 00:00:00.000000')
        ->and(DB::table('orders')->where('kitchen_id', $kitchen->id)->value('status'))->toBe('PENDING');
    $stripe->assertCalled('createCheckoutSession');
});

it('2 本目が注文のある日の行を握る間、締切の保存は 1205 で止まり、店の列も行も監査も書かない', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 01:28:00', 'UTC'));
    $kitchen = Kitchen::factory()->create();
    $owner = KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]);
    $site = Site::factory()->create();
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    $dayId = DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => '2026-12-03',
        'cutoff_at' => '2026-12-02 03:00:00.000000',
        'created_at' => '2026-12-01 00:00:00.000000',
        'updated_at' => '2026-12-01 00:00:00.000000',
    ]);
    DB::table('orders')->insert([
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
    $second = SecondConnection::open();
    SecondConnection::shortenLockWait(DB::connection());
    $second->beginTransaction();
    expect($second->table('service_days')->where('id', $dayId)->lockForUpdate()->value('id'))->toBe($dayId);
    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs($owner, 'kitchen')->put('/kitchen/shop/cutoff', ['cutoff_days_before' => '0', 'cutoff_minute' => '540']))
        ->toThrow(QueryException::class, '1205 Lock wait timeout exceeded');

    $second->rollBack();

    expect((array) DB::table('kitchens')->where('id', $kitchen->id)->first(['cutoff_days_before', 'cutoff_minute']))
        ->toBe(['cutoff_days_before' => 1, 'cutoff_minute' => 720])
        ->and(DB::table('service_days')->where('id', $dayId)->value('cutoff_at'))->toBe('2026-12-02 03:00:00.000000')
        ->and(AuditLog::query()->count())->toBe(0);
});
