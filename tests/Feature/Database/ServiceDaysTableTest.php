<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

/*
| お弁当の日の表（設計書 §10-3・§5-3）。列・索引・外部キー・CHECK・一意と、やり直しで落ちない形を確かめる。
*/

const SERVICE_DAYS_MIGRATION = '2026_12_06_000001_create_service_days_table.php';

beforeEach(function (): void {
    $this->kitchenA = DB::table('kitchens')->insertGetId(SchemaAssertions::KITCHEN_PREVIOUS_ROW);
    $this->kitchenB = DB::table('kitchens')->insertGetId(SchemaAssertions::KITCHEN_PREVIOUS_ROW);

    // 2026-12-10 のお弁当の日。締切は前日 12:00 JST（= 03:00 UTC）
    $this->day = [
        'kitchen_id' => $this->kitchenA,
        'service_date' => '2026-12-10',
        'cutoff_at' => '2026-12-09 03:00:00.000000',
        'created_at' => '2026-12-06 00:00:00.000000',
        'updated_at' => '2026-12-06 00:00:00.000000',
    ];
});

it('service_days の列・索引・外部キー・CHECK は決めた形で、status は utf8mb4_0900_bin', function (): void {
    expect(SchemaAssertions::columnTypes('service_days'))->toBe([
        'id' => 'bigint unsigned not null',
        'kitchen_id' => 'bigint unsigned not null',
        'service_date' => 'date not null',
        'status' => 'varchar(20) not null',
        'cutoff_at' => 'datetime(6) not null',
        'created_at' => 'datetime(6) not null',
        'updated_at' => 'datetime(6) not null',
    ]);

    expect(SchemaAssertions::collation('service_days', 'status'))->toBe('utf8mb4_0900_bin');

    // kitchen_id の外部キーは一意 (kitchen_id, service_date) を使う
    expect(SchemaAssertions::indexes('service_days'))->toBe([
        'primary' => [['id'], true],
        'service_days_id_kitchen_id_unique' => [['id', 'kitchen_id'], true],
        'service_days_kitchen_id_service_date_unique' => [['kitchen_id', 'service_date'], true],
    ]);

    expect(SchemaAssertions::foreignKeys('service_days'))->toBe([
        ['service_days_kitchen_id_foreign', ['kitchen_id'], 'kitchens', ['id'], 'restrict', 'restrict'],
    ]);

    expect(SchemaAssertions::checkConstraints('service_days'))->toBe(['service_days_status_check']);

    // 状態の既定は OPEN。締切はマイクロ秒まで残す
    $id = DB::table('service_days')->insertGetId([...$this->day, 'cutoff_at' => '2026-12-09 03:00:00.123456']);
    expect((array) DB::table('service_days')->where('id', $id)->first(['status', 'cutoff_at']))
        ->toBe(['status' => 'OPEN', 'cutoff_at' => '2026-12-09 03:00:00.123456']);
});

it('CHECK は status の 3 つの値を通す', function (string $status): void {
    $id = DB::table('service_days')->insertGetId([...$this->day, 'status' => $status]);

    expect(DB::table('service_days')->where('id', $id)->value('status'))->toBe($status);
})->with(['OPEN', 'CLOSED', 'DISPATCHED']);

it('CHECK は status の外の値を断る', function (string $status): void {
    expect(fn () => DB::table('service_days')->insert([...$this->day, 'status' => $status]))
        ->toThrow(QueryException::class, 'service_days_status_check');

    expect(DB::table('service_days')->count())->toBe(0);
})->with([
    '外の値' => 'CANCELED',
    '空' => '',
    '小文字' => 'open',
    '後ろに空白' => 'OPEN ',
]);

it('CHECK は書き換えでも効く', function (): void {
    $id = DB::table('service_days')->insertGetId($this->day);

    expect(fn () => DB::table('service_days')->where('id', $id)->update(['status' => 'PAID']))
        ->toThrow(QueryException::class, 'service_days_status_check');
    expect(DB::table('service_days')->where('id', $id)->value('status'))->toBe('OPEN');
});

it('お弁当の日は店 × 日に 1 つで、同じ店の別の日・別の店の同じ日には入れられる', function (): void {
    DB::table('service_days')->insert($this->day);
    DB::table('service_days')->insert([...$this->day, 'service_date' => '2026-12-11']);
    DB::table('service_days')->insert([...$this->day, 'kitchen_id' => $this->kitchenB]);

    expect(fn () => DB::table('service_days')->insert([...$this->day, 'status' => 'CLOSED']))
        ->toThrow(QueryException::class, 'service_days_kitchen_id_service_date_unique');

    expect(DB::table('service_days')->count())->toBe(3);
});

it('同じ店と日の 2 つ目の INSERT … ON DUPLICATE KEY UPDATE id = id は、行を増やさず今の行を変えない', function (): void {
    // 作成の前に流す 1 文の形（計画 A-1）
    $insert = fn (string $cutoff, string $status) => DB::statement(
        'INSERT INTO service_days (kitchen_id, service_date, status, cutoff_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id',
        [$this->kitchenA, '2026-12-10', $status, $cutoff, '2026-12-06 00:00:00.000000', '2026-12-06 00:00:00.000000'],
    );

    $insert('2026-12-09 03:00:00.000000', 'OPEN');
    $before = (array) DB::table('service_days')->first();

    $insert('2026-12-09 04:00:00.000000', 'CLOSED');

    expect(DB::table('service_days')->count())->toBe(1)
        ->and((array) DB::table('service_days')->first())->toBe($before);
});

it('service_days は無い店を指せず、お弁当の日のある店は消せず、店を付け替えられない', function (): void {
    $missingKitchenId = (int) DB::table('kitchens')->max('id') + 1;

    expect(fn () => DB::table('service_days')->insert([...$this->day, 'kitchen_id' => $missingKitchenId]))
        ->toThrow(QueryException::class, 'service_days_kitchen_id_foreign');

    DB::table('service_days')->insert($this->day);

    expect(fn () => DB::table('kitchens')->where('id', $this->kitchenA)->delete())
        ->toThrow(QueryException::class, 'service_days_kitchen_id_foreign');
    expect(fn () => DB::table('kitchens')->where('id', $this->kitchenA)->update(['id' => $missingKitchenId]))
        ->toThrow(QueryException::class, 'service_days_kitchen_id_foreign');
});

/*
| ここから下は DDL を流す。DDL がトランザクションを確定させると、RefreshDatabase は次のテストの前に migrate:fresh を流し直す。
| finally の up は、同じテストの中で後の検査を続けるための物。
| orders が service_days(id, kitchen_id) を指すので、先に注文の表を外し、最後に戻す。
*/

it('migration は 2 回流しても落ちない', function (): void {
    try {
        SchemaAssertions::dropOrderTables();
        SchemaAssertions::loadMigration(SERVICE_DAYS_MIGRATION)->down();
        expect(Schema::hasTable('service_days'))->toBeFalse();

        SchemaAssertions::loadMigration(SERVICE_DAYS_MIGRATION)->up();
        $before = SchemaAssertions::snapshot('service_days');

        SchemaAssertions::loadMigration(SERVICE_DAYS_MIGRATION)->up();

        expect(SchemaAssertions::snapshot('service_days'))->toBe($before);
    } finally {
        SchemaAssertions::loadMigration(SERVICE_DAYS_MIGRATION)->up();
        SchemaAssertions::restoreOrderTables();
    }
});

it('migration は、途中で落ちて索引・外部キー・CHECK が無い表に、やり直しで足す', function (): void {
    $before = SchemaAssertions::snapshot('service_days');

    try {
        SchemaAssertions::dropOrderTables();
        DB::statement('ALTER TABLE service_days DROP CONSTRAINT service_days_status_check');

        // 外部キーが使う索引は、外部キーを先に外す
        Schema::table('service_days', function ($table): void {
            $table->dropForeign('service_days_kitchen_id_foreign');
        });
        Schema::table('service_days', function ($table): void {
            $table->dropUnique('service_days_id_kitchen_id_unique');
            $table->dropUnique('service_days_kitchen_id_service_date_unique');
        });

        expect(SchemaAssertions::indexes('service_days'))->toBe(['primary' => [['id'], true]])
            ->and(Schema::getForeignKeys('service_days'))->toBe([])
            ->and(SchemaAssertions::checkConstraints('service_days'))->toBe([]);

        SchemaAssertions::loadMigration(SERVICE_DAYS_MIGRATION)->up();

        expect(SchemaAssertions::snapshot('service_days'))->toBe($before);
    } finally {
        SchemaAssertions::loadMigration(SERVICE_DAYS_MIGRATION)->up();
        SchemaAssertions::restoreOrderTables();
    }
});
