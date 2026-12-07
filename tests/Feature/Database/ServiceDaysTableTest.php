<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

/*
| お弁当の日の表（設計書 §10-3・§5-3）。店 × 日に 1 つ（注文の作成が頼る一意）を確かめる。
*/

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

it('お弁当の日は店 × 日に 1 つで、同じ店の別の日・別の店の同じ日には入れられる', function (): void {
    DB::table('service_days')->insert($this->day);
    DB::table('service_days')->insert([...$this->day, 'service_date' => '2026-12-11']);
    DB::table('service_days')->insert([...$this->day, 'kitchen_id' => $this->kitchenB]);

    expect(fn () => DB::table('service_days')->insert([...$this->day, 'status' => 'CLOSED']))
        ->toThrow(QueryException::class, 'service_days_kitchen_id_service_date_unique');

    expect(DB::table('service_days')->count())->toBe(3);
});
