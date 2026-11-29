<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

const ACTOR_TYPE_COLLATION_MIGRATION = '2026_12_01_000007_change_audit_logs_actor_type_collation.php';

it('audit_logs の列は決めた形で、updated_at を持たない', function (): void {
    expect(SchemaAssertions::columnTypes('audit_logs'))->toBe([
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

    // 大文字と小文字・後ろの空白を CHECK が見分ける照合
    $actorType = collect(Schema::getColumns('audit_logs'))->firstWhere('name', 'actor_type');
    expect($actorType['collation'] ?? null)->toBe('utf8mb4_0900_bin');
});

it('cron_heartbeats の列は決めた形で、name が主キー', function (): void {
    expect(SchemaAssertions::columnTypes('cron_heartbeats'))->toBe([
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
})->with(['USER', 'OPERATORS', 'KITCHEN', '', 'operator', 'OPERATOR ']);

/*
| ここから下は DDL を流す。MySQL の DDL は RefreshDatabase のトランザクションを確定させるので、
| 各テストは表を元の形に戻して終える。
*/

it('migration は 2 回流しても落ちない', function (string $file, string $table): void {
    $migration = SchemaAssertions::loadMigration($file);
    $collation = SchemaAssertions::loadMigration(ACTOR_TYPE_COLLATION_MIGRATION);

    try {
        $migration->down();
        expect(Schema::hasTable($table))->toBeFalse();

        $migration->up();
        $before = SchemaAssertions::snapshot($table);

        $migration->up();

        expect(SchemaAssertions::snapshot($table))->toBe($before);
    } finally {
        // 途中で落ちても、後のテストのために表を元の形に戻す（up は何度流しても落ちない）。
        // 作り直した audit_logs は照合が既定に戻るので、照合の migration も流す
        $migration->up();
        $collation->up();
    }
})->with([
    'audit_logs' => ['2026_11_29_000001_create_audit_logs_table.php', 'audit_logs'],
    'cron_heartbeats' => ['2026_11_29_000002_create_cron_heartbeats_table.php', 'cron_heartbeats'],
]);

it('audit_logs の migration は、途中で落ちて索引と CHECK が無い表に、やり直しで足す', function (): void {
    $migration = SchemaAssertions::loadMigration('2026_11_29_000001_create_audit_logs_table.php');

    try {
        DB::statement('ALTER TABLE audit_logs DROP CONSTRAINT audit_logs_actor_type_check');
        Schema::table('audit_logs', function ($table): void {
            $table->dropIndex('audit_logs_target_type_target_id_index');
            $table->dropIndex('audit_logs_created_at_index');
        });
        expect(SchemaAssertions::checkConstraints('audit_logs'))->toBe([]);

        $migration->up();

        expect(SchemaAssertions::checkConstraints('audit_logs'))->toBe(['audit_logs_actor_type_check'])
            ->and(Schema::hasIndex('audit_logs', 'audit_logs_target_type_target_id_index'))->toBeTrue()
            ->and(Schema::hasIndex('audit_logs', 'audit_logs_created_at_index'))->toBeTrue();
    } finally {
        // 途中で落ちても、後のテストのために表を元の形に戻す（up は何度流しても落ちない）
        $migration->up();
    }
});

it('actor_type の照合の migration は、既定の照合の列を変え、2 回流しても落ちない', function (): void {
    $migration = SchemaAssertions::loadMigration(ACTOR_TYPE_COLLATION_MIGRATION);
    $collation = fn (): mixed => collect(Schema::getColumns('audit_logs'))->firstWhere('name', 'actor_type')['collation'] ?? null;

    try {
        $migration->down();
        expect($collation())->toBe('utf8mb4_unicode_ci');

        $migration->up();
        $before = SchemaAssertions::snapshot('audit_logs');
        expect($collation())->toBe('utf8mb4_0900_bin');

        $migration->up();

        // 列の型・索引・CHECK は変わらない
        expect(SchemaAssertions::snapshot('audit_logs'))->toBe($before)
            ->and($collation())->toBe('utf8mb4_0900_bin')
            ->and(SchemaAssertions::columnTypes('audit_logs')['actor_type'])->toBe('varchar(20) not null')
            ->and(SchemaAssertions::checkConstraints('audit_logs'))->toBe(['audit_logs_actor_type_check']);
    } finally {
        // 途中で落ちても、後のテストのために表を元の形に戻す（up は何度流しても落ちない）
        $migration->up();
    }
});
