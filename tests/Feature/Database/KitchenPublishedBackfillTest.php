<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

// 店が自分で公開を外した店を掲載の形に戻す migration（設計書 D-62）。

/**
 * 状態の列を決めた kitchens の行を書き、id を返す（モデルの守りを通さず、前の版のデータの形を作る）。
 *
 * @param  array<string, mixed>  $columns
 */
function backfillTestKitchen(array $columns): int
{
    return DB::table('kitchens')->insertGetId([...SchemaAssertions::KITCHEN_PREVIOUS_ROW, ...$columns]);
}

/**
 * kitchens の行を、DB の生の値で返す（id の順）。
 *
 * @return list<array<string, mixed>>
 */
function backfillTestRows(): array
{
    return DB::table('kitchens')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
}

it('始めた店（APPROVED・SUSPENDED・消した行も）の null の published_at を PHP の今で立て、ほかの行は変えず、2 回当てても変わらない', function (): void {
    $suspendedAt = '2026-12-02 00:00:00.000000';
    $publishedAt = '2026-12-01 09:00:00.000000';
    $approved = backfillTestKitchen(['status' => 'APPROVED', 'approved_via' => 'AUTO']);
    $suspended = backfillTestKitchen(['status' => 'SUSPENDED', 'approved_via' => 'AUTO', 'suspended_at' => $suspendedAt]);
    $deleted = backfillTestKitchen(['status' => 'APPROVED', 'approved_via' => 'AUTO', 'deleted_at' => $suspendedAt]);
    $published = backfillTestKitchen(['status' => 'APPROVED', 'approved_via' => 'AUTO', 'published_at' => $publishedAt]);
    $draft = backfillTestKitchen(['status' => 'DRAFT']);
    $untouched = array_filter(backfillTestRows(), fn (array $row): bool => in_array($row['id'], [$published, $draft], true));

    $now = CarbonImmutable::parse('2026-12-07 03:04:05.123456', 'UTC');
    $this->travelTo($now);
    $migration = SchemaAssertions::loadMigration('2026_12_07_000001_backfill_published_at_on_started_kitchens.php');
    $migration->up();

    $rows = array_column(backfillTestRows(), null, 'id');
    foreach ([$approved, $suspended, $deleted] as $id) {
        expect($rows[$id]['published_at'])->toBe('2026-12-07 03:04:05.123456')
            ->and($rows[$id]['updated_at'])->toBe('2026-12-07 03:04:05.123456');
    }
    expect($rows[$suspended]['status'])->toBe('SUSPENDED')
        ->and($rows[$suspended]['suspended_at'])->toBe($suspendedAt)
        ->and(array_intersect_key($rows, array_flip([$published, $draft])))->toBe(array_column($untouched, null, 'id'))
        ->and(DB::table('kitchens')->whereIn('status', ['APPROVED', 'SUSPENDED'])->whereNull('published_at')->count())->toBe(0)
        ->and($rows[$draft]['published_at'])->toBeNull();

    // やり直しても同じ（null の行だけを書く）
    $before = backfillTestRows();
    $this->travel(1)->hours();
    $migration->up();
    expect(backfillTestRows())->toBe($before);

    // down は何もしない
    $migration->down();
    expect(backfillTestRows())->toBe($before);
});
