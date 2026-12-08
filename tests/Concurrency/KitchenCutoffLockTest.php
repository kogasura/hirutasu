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
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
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
