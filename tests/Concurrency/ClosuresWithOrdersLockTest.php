<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
use App\Models\Scopes\KitchenScope;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Support\SecondConnection;
use Tests\TestCase;

// SchemaLockSmokeTest と同じ形（uses・afterEach）で片付ける（設計書 §16-4）。
uses(TestCase::class, DatabaseTruncation::class);

/*
| 休業日にする tx のロックの順（M3 の計画 A-5・A-17）。
| 休業日にするときは、先にその日のお弁当の日の行を FOR UPDATE してから注文を数える。
| 2 本目（注文を作る側の役）がその日の行を握っている間、1 本目の休業日にする口は 1205 で止まり、休業日の行を書かない。
| お弁当の日の行が無い日は何もロックしないので、休業日にする tx の途中で、2 本目がその日の最初の注文を作って確定しうる。
| そのときは、休業日の行を入れた後の数え直しで見つけて、休業日を戻す（1 日なら断る・祝日なら飛ばす）。
| 今日は JST の 2026-11-10。2027-05 の祝日は 05-03・05-04・05-05。
*/

/**
 * その店のその日のお弁当の日を作り、id を返す。
 */
function closuresWithOrdersLockDay(Kitchen $kitchen, string $date): int
{
    return DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => $date,
        'cutoff_at' => '2026-12-01 03:00:00.000000',
        'created_at' => '2026-11-09 00:00:00.000000',
        'updated_at' => '2026-11-09 00:00:00.000000',
    ]);
}

/**
 * その店の休業日の数。
 */
function closuresWithOrdersLockCount(Kitchen $kitchen): int
{
    return KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->where('kitchen_id', $kitchen->id)->count();
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 15:30:00', 'UTC'));
    $this->kitchen = Kitchen::factory()->create();
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->day = closuresWithOrdersLockDay($this->kitchen, '2026-12-04');
    $this->holiday = closuresWithOrdersLockDay($this->kitchen, '2027-05-04');
    $this->actingAs($this->owner, 'kitchen');
});

afterEach(function (): void {
    SecondConnection::close();

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    $this->truncateTablesForAllConnections();
});

/**
 * 2 本目でお弁当の日の行を FOR UPDATE で握り、1 本目の待ちを短くする。
 */
function closuresWithOrdersLockHold(int $dayId): void
{
    $second = SecondConnection::open();
    SecondConnection::shortenLockWait(DB::connection());
    $second->beginTransaction();
    expect($second->table('service_days')->where('id', $dayId)->lockForUpdate()->value('id'))->toBe($dayId);
}

it('2 本目がその日のお弁当の日の行を握る間、1 日を休業日にする口は 1205 で止まり、行を書かない', function (): void {
    closuresWithOrdersLockHold($this->day);
    $this->withoutExceptionHandling();

    expect(fn () => $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '1']))
        ->toThrow(QueryException::class, '1205 Lock wait timeout exceeded');

    expect(closuresWithOrdersLockCount($this->kitchen))->toBe(0);
});

it('2 本目が別の日の行を握っていても、1 日を休業日にする口は通る', function (): void {
    closuresWithOrdersLockHold($this->holiday);

    $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '1'])
        ->assertSessionHas('notice.text', '12月4日を休業日にしました');

    expect(closuresWithOrdersLockCount($this->kitchen))->toBe(1);
});

it('2 本目が祝日のお弁当の日の行を握る間、祝日をまとめて入れる口は 1205 で止まり、どの日も書かない', function (): void {
    closuresWithOrdersLockHold($this->holiday);
    $this->withoutExceptionHandling();

    expect(fn () => $this->post('/kitchen/closures/holidays', ['month' => '2027-05']))
        ->toThrow(QueryException::class, '1205 Lock wait timeout exceeded');

    expect(closuresWithOrdersLockCount($this->kitchen))->toBe(0);
});

/**
 * 1 本目が休業日の行を FOR UPDATE で読んだ直後（数えた後・入れる前）に、2 本目でその日の最初の注文を作って確定する。
 * 注文を作る側の役（A-1: 日の行を 1 文で作り、PENDING の注文を足す）。
 */
function closuresWithOrdersLockOrderDuring(Kitchen $kitchen, string $date): void
{
    $site = Site::factory()->create();
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    $sellerId = Seller::factory()->create()->id;
    $second = SecondConnection::open();
    $done = false;

    DB::listen(function (QueryExecuted $query) use ($second, $kitchen, $date, $site, $sellerId, &$done): void {
        if ($done || $query->connectionName === SecondConnection::NAME
            || ! str_contains($query->sql, 'kitchen_closures') || ! str_contains($query->sql, 'for update')) {
            return;
        }

        $done = true;
        $dayId = $second->table('service_days')->insertGetId([
            'kitchen_id' => $kitchen->id,
            'service_date' => $date,
            'cutoff_at' => '2026-12-01 03:00:00.000000',
            'created_at' => '2026-11-09 00:00:00.000000',
            'updated_at' => '2026-11-09 00:00:00.000000',
        ]);
        $second->table('orders')->insert([
            'service_day_id' => $dayId,
            'site_id' => $site->id,
            'kitchen_id' => $kitchen->id,
            'status' => 'PENDING',
            'hold_expires_at' => '2026-11-09 15:40:00.000000',
            'livemode' => false,
            'amount' => 1300,
            'site_name_snapshot' => $site->name,
            'site_prefecture_snapshot' => $site->prefecture,
            'site_address_snapshot' => $site->address,
            'seller_id' => $sellerId,
            'stripe_account_id' => 'acct_1TestAccount',
            'access_token_hash' => hash('sha256', 'closures-with-orders-lock-'.$date),
            'notice_consent_version' => '2026-11-01',
            'created_at' => '2026-11-09 15:30:00.000000',
            'updated_at' => '2026-11-09 15:30:00.000000',
        ]);
    });
}

it('お弁当の日の行が無い日に、休業日にする途中で最初の注文が確定したら、1 日を休業日にする口は断り、行も監査も書かない', function (): void {
    closuresWithOrdersLockOrderDuring($this->kitchen, '2026-12-03');

    $this->post('/kitchen/closures/toggle', ['date' => '2026-12-03', 'closed' => '1'])
        ->assertSessionHas('notice.text', '12月3日は注文があるので休業日にできません');

    expect(closuresWithOrdersLockCount($this->kitchen))->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0)
        ->and(DB::table('orders')->where('kitchen_id', $this->kitchen->id)->where('status', 'PENDING')->count())->toBe(1);
});

it('数え直しの後にその日の最初の注文の tx が始まると、ロックを取らない読みは確定前の休業日を見ず、FOR SHARE の読みは休業日の tx を待つ', function (): void {
    // 注文を作る側への契約（ClosureCalendar の docblock）: 日の行を FOR UPDATE した後、休業日の行をロックを取って読む
    $second = SecondConnection::open();
    SecondConnection::shortenLockWait($second);
    $kitchenId = $this->kitchen->id;
    $seen = ['plain' => null, 'share' => null];
    $serviceDayLocks = 0;

    DB::listen(function (QueryExecuted $query) use ($second, $kitchenId, &$seen, &$serviceDayLocks): void {
        if ($query->connectionName === SecondConnection::NAME
            || ! str_contains($query->sql, 'service_days') || ! str_contains($query->sql, 'for update')) {
            return;
        }

        // 1 本目の 2 回目の service_days … FOR UPDATE が数え直し（休業日の行は入れたが、まだ確定していない）
        if (++$serviceDayLocks !== 2) {
            return;
        }

        $second->table('service_days')->insert([
            'kitchen_id' => $kitchenId,
            'service_date' => '2026-12-03',
            'cutoff_at' => '2026-12-01 03:00:00.000000',
            'created_at' => '2026-11-09 00:00:00.000000',
            'updated_at' => '2026-11-09 00:00:00.000000',
        ]);
        $second->beginTransaction();
        $second->table('service_days')->where('kitchen_id', $kitchenId)->where('service_date', '2026-12-03')->lockForUpdate()->value('id');
        $closures = static fn () => $second->table('kitchen_closures')->where('kitchen_id', $kitchenId)->where('date', '2026-12-03');
        $seen['plain'] = $closures()->count();

        try {
            $seen['share'] = $closures()->sharedLock()->count();
        } catch (QueryException $e) {
            $seen['share'] = $e->getMessage();
        }

        $second->rollBack();
    });

    $this->post('/kitchen/closures/toggle', ['date' => '2026-12-03', 'closed' => '1'])
        ->assertSessionHas('notice.text', '12月3日を休業日にしました');

    expect($serviceDayLocks)->toBe(2)
        ->and($seen['plain'])->toBe(0)
        ->and($seen['share'])->toContain('1205 Lock wait timeout exceeded')
        ->and(closuresWithOrdersLockCount($this->kitchen))->toBe(1);
});

it('2 本目がその日のお弁当の日の行を握る間、臨時営業の日を休みに戻す口は 1205 で止まり、臨時営業の行を消さない（D-63）', function (): void {
    // 12-05 は土曜（毎週は休み）
    $saturday = closuresWithOrdersLockDay($this->kitchen, '2026-12-05');
    KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-05']);
    closuresWithOrdersLockHold($saturday);
    $this->withoutExceptionHandling();

    expect(fn () => $this->post('/kitchen/closures/toggle', ['date' => '2026-12-05', 'closed' => '1']))
        ->toThrow(QueryException::class, '1205 Lock wait timeout exceeded');

    expect(KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->sole()->is_open)->toBeTrue();
});

it('お弁当の日の行が無い臨時営業の日に、休みに戻す途中で最初の注文が確定したら、断って臨時営業の行を残す（D-63）', function (): void {
    KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-05']);
    closuresWithOrdersLockOrderDuring($this->kitchen, '2026-12-05');

    $this->post('/kitchen/closures/toggle', ['date' => '2026-12-05', 'closed' => '1'])
        ->assertSessionHas('notice.text', '12月5日は注文があるので休業日にできません');

    expect(KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->sole()->is_open)->toBeTrue()
        ->and(AuditLog::query()->count())->toBe(0)
        ->and(DB::table('orders')->where('kitchen_id', $this->kitchen->id)->where('status', 'PENDING')->count())->toBe(1);
});

it('決まりと同じ向きの営業の行が残る祝日に、休みへ書き換える途中で最初の注文が確定したら、行を営業に戻して飛ばす（D-63）', function (): void {
    // 2027-05-05（水・こどもの日）は毎週の決まりで営業。決まりと同じ向きの営業の行が残っている
    $row = KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2027-05-05']);
    closuresWithOrdersLockOrderDuring($this->kitchen, '2027-05-05');

    $this->post('/kitchen/closures/holidays', ['month' => '2027-05'])
        ->assertSessionHas('notice.text', '祝日を 2 日、休業日にしました。注文のある 1 日は休業日にできません');

    $kept = KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->where('kitchen_id', $this->kitchen->id)
        ->where('date', '2027-05-05')->sole();

    expect($kept->id)->toBe($row->id)
        ->and($kept->is_open)->toBeTrue()
        ->and(DB::table('orders')->where('kitchen_id', $this->kitchen->id)->where('status', 'PENDING')->count())->toBe(1);
});

it('お弁当の日の行が無い祝日に、入れる途中で最初の注文が確定したら、祝日をまとめて入れる口はその日を飛ばす', function (): void {
    closuresWithOrdersLockOrderDuring($this->kitchen, '2027-05-05');

    $this->post('/kitchen/closures/holidays', ['month' => '2027-05'])
        ->assertSessionHas('notice.text', '祝日を 2 日、休業日にしました。注文のある 1 日は休業日にできません');

    $dates = KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->where('kitchen_id', $this->kitchen->id)
        ->orderBy('date')->get()->map(static fn (KitchenClosure $row): string => $row->date->format('Y-m-d'))->all();
    $audit = AuditLog::query()->where('action', 'kitchen.closure_holidays_added')->sole();

    expect($dates)->toBe(['2027-05-03', '2027-05-04'])
        ->and($audit->metadata)->toEqual(['detail' => ['month' => '2027-05', 'count' => 2]]);
});
