<?php

declare(strict_types=1);

use App\Models\Kitchen;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Support\SecondConnection;
use Tests\TestCase;

// tests/Pest.php の in() は Feature と Guard だけなので、この組はファイルごとに TestCase と片付け方を付ける。
// 同時実行の試験のファイルは、この uses と下の afterEach（2 本目を閉じる・tx を戻す・truncate）の 3 つを写す（設計書 §16-4）。
// RefreshDatabase は使わない（行が確定せず 2 本目から見えない。SecondConnection::open が止める）
uses(TestCase::class, DatabaseTruncation::class);

/*
| 同時実行のテストの土台（設計書 §14-4）が走ることを見る 1 本。
| 行を確定させ、2 本目の接続から見えて、2 本目がお弁当の日の行を FOR SHARE で握る間、1 本目の FOR UPDATE が 1205 になること。
| 注文の作成・PAID のロックの順は、それを作る PR の試験が同じ形で見る。
*/

beforeEach(function (): void {
    $kitchen = Kitchen::factory()->create();

    $day = fn (string $date): int => DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => $date,
        'cutoff_at' => '2026-12-09 03:00:00.000000',
        'created_at' => '2026-12-06 00:00:00.000000',
        'updated_at' => '2026-12-06 00:00:00.000000',
    ]);
    $this->day = $day('2026-12-10');
    $this->otherDay = $day('2026-12-11');
});

afterEach(function (): void {
    SecondConnection::close();

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    // 確定した行を残さない（後に同じ処理で走る RefreshDatabase の試験に持ち越さない）
    $this->truncateTablesForAllConnections();
});

it('2 本目の接続は、同じテストの DB に既定の接続と同じ設定でつながる', function (): void {
    $second = SecondConnection::open();

    $session = fn ($connection): array => (array) $connection->selectOne(
        'SELECT DATABASE() AS db, @@SESSION.time_zone AS tz, @@SESSION.transaction_isolation AS iso',
    );

    expect($session($second))->toMatchArray(['tz' => '+00:00', 'iso' => 'READ-COMMITTED'])
        ->and($session($second)['db'])->toEndWith('_test')
        ->and($session($second))->toBe($session(DB::connection()));
});

it('既定の接続が tx の中なら、2 本目の接続を開かずに止める（RefreshDatabase の中では行が見えない）', function (): void {
    DB::beginTransaction();

    expect(fn () => SecondConnection::open())
        ->toThrow(LogicException::class, '2 本目の接続は、既定の接続が tx の外のときに開きます');

    DB::rollBack();
    expect(SecondConnection::open()->table('service_days')->where('id', $this->day)->exists())->toBeTrue();
});

it('2 本目がお弁当の日の行を FOR SHARE で握る間、1 本目の FOR UPDATE は 1205 になり、別の日は握れて、離せば握れる', function (): void {
    $second = SecondConnection::open();
    SecondConnection::shortenLockWait(DB::connection());

    $second->beginTransaction();
    // 1 本目で確定した行が 2 本目から見える（tx で包まない）。見えないと FOR SHARE が何も握らない
    expect($second->table('service_days')->where('id', $this->day)->sharedLock()->first())->not->toBeNull();

    DB::beginTransaction();
    expect(fn () => DB::table('service_days')->where('id', $this->day)->lockForUpdate()->first())
        ->toThrow(QueryException::class, '1205 Lock wait timeout exceeded');

    expect(DB::table('service_days')->where('id', $this->otherDay)->lockForUpdate()->value('id'))->toBe($this->otherDay);
    DB::rollBack();

    $second->rollBack();

    DB::beginTransaction();
    expect(DB::table('service_days')->where('id', $this->day)->lockForUpdate()->value('id'))->toBe($this->day);
    DB::rollBack();
});
