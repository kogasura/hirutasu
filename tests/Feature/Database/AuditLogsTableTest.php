<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

/**
 * migration のファイルを読み、その物を返す。
 */
function loadMigrationFile(string $file): Migration
{
    $migration = require database_path('migrations/'.$file);
    assert($migration instanceof Migration);

    return $migration;
}

/**
 * 表の CHECK の名前の一覧。
 *
 * @return list<string>
 */
function tableCheckConstraints(string $table): array
{
    /** @var list<string> */
    return DB::table('information_schema.TABLE_CONSTRAINTS')
        ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
        ->where('TABLE_NAME', $table)
        ->where('CONSTRAINT_TYPE', 'CHECK')
        ->orderBy('CONSTRAINT_NAME')
        ->pluck('CONSTRAINT_NAME')
        ->all();
}

/**
 * 列の型の一覧（列名 => COLUMN_TYPE と NULL の可否）。
 *
 * @return array<string, string>
 */
function tableColumnTypes(string $table): array
{
    $columns = [];

    foreach (Schema::getColumns($table) as $column) {
        $columns[$column['name']] = $column['type'].($column['nullable'] ? ' null' : ' not null');
    }

    return $columns;
}

it('audit_logs の列は決めた形で、updated_at を持たない', function (): void {
    expect(tableColumnTypes('audit_logs'))->toBe([
        'id' => 'bigint unsigned not null',
        'actor_type' => 'varchar(20) not null',
        'actor_id' => 'bigint unsigned null',
        'action' => 'varchar(100) not null',
        'target_type' => 'varchar(50) null',
        'target_id' => 'varchar(64) null',
        'metadata' => 'json null',
        'created_at' => 'datetime(6) not null',
    ]);

    $indexes = collect(Schema::getIndexes('audit_logs'))
        ->mapWithKeys(fn (array $index): array => [$index['name'] => $index['columns']])
        ->all();

    expect($indexes)->toBe([
        'audit_logs_created_at_index' => ['created_at'],
        'audit_logs_target_type_target_id_index' => ['target_type', 'target_id'],
        'primary' => ['id'],
    ]);

    // 実行者を 1 つの表に縛らない
    expect(Schema::getForeignKeys('audit_logs'))->toBe([]);
});

it('cron_heartbeats の列は決めた形で、name が主キー', function (): void {
    expect(tableColumnTypes('cron_heartbeats'))->toBe([
        'name' => 'varchar(64) not null',
        'last_success_at' => 'datetime(6) not null',
    ]);

    $primary = collect(Schema::getIndexes('cron_heartbeats'))->firstWhere('primary', true);
    expect($primary['columns'] ?? null)->toBe(['name']);
});

it('audit_logs の CHECK は actor_type の 5 値を通す', function (string $actorType): void {
    DB::table('audit_logs')->insert([
        'actor_type' => $actorType,
        'action' => 'test.check',
        'created_at' => '2026-11-29 00:00:00.000000',
    ]);

    expect(DB::table('audit_logs')->where('actor_type', $actorType)->count())->toBe(1);
})->with(['OPERATOR', 'KITCHEN_OWNER', 'GUEST', 'WEBHOOK', 'CRON']);

it('audit_logs の CHECK は actor_type の外の値を断る', function (string $actorType): void {
    expect(fn () => DB::table('audit_logs')->insert([
        'actor_type' => $actorType,
        'action' => 'test.check',
        'created_at' => '2026-11-29 00:00:00.000000',
    ]))->toThrow(QueryException::class, 'audit_logs_actor_type_check');
})->with(['USER', 'OPERATORS', 'KITCHEN', '']);

/*
| ここから下は DDL を流す。MySQL の DDL は RefreshDatabase のトランザクションを確定させるので、
| 各テストは表を元の形に戻して終える。
*/

it('migration は 2 回流しても落ちない', function (string $file, string $table): void {
    $migration = loadMigrationFile($file);

    try {
        $migration->down();
        expect(Schema::hasTable($table))->toBeFalse();

        $migration->up();
        $columns = tableColumnTypes($table);
        $indexes = Schema::getIndexes($table);
        $checks = tableCheckConstraints($table);

        $migration->up();

        expect(tableColumnTypes($table))->toBe($columns)
            ->and(Schema::getIndexes($table))->toBe($indexes)
            ->and(tableCheckConstraints($table))->toBe($checks);
    } finally {
        // 途中で落ちても、後のテストのために表を元の形に戻す（up は何度流しても落ちない）
        $migration->up();
    }
})->with([
    'audit_logs' => ['2026_11_29_000001_create_audit_logs_table.php', 'audit_logs'],
    'cron_heartbeats' => ['2026_11_29_000002_create_cron_heartbeats_table.php', 'cron_heartbeats'],
]);

it('audit_logs の migration は、途中で落ちて索引と CHECK が無い表に、やり直しで足す', function (): void {
    $migration = loadMigrationFile('2026_11_29_000001_create_audit_logs_table.php');

    try {
        DB::statement('ALTER TABLE audit_logs DROP CONSTRAINT audit_logs_actor_type_check');
        Schema::table('audit_logs', function ($table): void {
            $table->dropIndex('audit_logs_target_type_target_id_index');
            $table->dropIndex('audit_logs_created_at_index');
        });
        expect(tableCheckConstraints('audit_logs'))->toBe([]);

        $migration->up();

        expect(tableCheckConstraints('audit_logs'))->toBe(['audit_logs_actor_type_check'])
            ->and(Schema::hasIndex('audit_logs', 'audit_logs_target_type_target_id_index'))->toBeTrue()
            ->and(Schema::hasIndex('audit_logs', 'audit_logs_created_at_index'))->toBeTrue();
    } finally {
        // 途中で落ちても、後のテストのために表を元の形に戻す（up は何度流しても落ちない）
        $migration->up();
    }
});
