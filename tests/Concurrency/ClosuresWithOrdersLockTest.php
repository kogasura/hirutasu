<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
use App\Models\Scopes\KitchenScope;
use Carbon\CarbonImmutable;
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
