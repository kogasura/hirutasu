<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

/*
| 現場の QR の表（設計書 §10-3）。現場 × 店に 1 枚と、token_hash の一意を確かめる。
*/

beforeEach(function (): void {
    $this->site = [
        'name' => '丸の内の現場',
        'prefecture' => 13,
        'address' => '千代田区丸の内 1-1-1',
        'created_at' => '2026-12-03 00:00:00.000000',
        'updated_at' => '2026-12-03 00:00:00.000000',
    ];

    $this->qr = [
        'token_hash' => str_repeat('a', 64),
        'issued_at' => '2026-12-03 00:00:00.000000',
        'created_at' => '2026-12-03 00:00:00.000000',
        'updated_at' => '2026-12-03 00:00:00.000000',
    ];
});

it('現場 × 店の QR は 1 枚だけで、同じ現場の別の店・同じ店の別の現場には作れる', function (): void {
    $siteA = DB::table('sites')->insertGetId($this->site);
    $siteB = DB::table('sites')->insertGetId($this->site);
    $kitchenA = DB::table('kitchens')->insertGetId(SchemaAssertions::KITCHEN_PREVIOUS_ROW);
    $kitchenB = DB::table('kitchens')->insertGetId(SchemaAssertions::KITCHEN_PREVIOUS_ROW);

    DB::table('site_qrs')->insert([...$this->qr, 'site_id' => $siteA, 'kitchen_id' => $kitchenA]);
    DB::table('site_qrs')->insert([...$this->qr, 'site_id' => $siteA, 'kitchen_id' => $kitchenB, 'token_hash' => str_repeat('b', 64)]);
    DB::table('site_qrs')->insert([...$this->qr, 'site_id' => $siteB, 'kitchen_id' => $kitchenA, 'token_hash' => str_repeat('c', 64)]);

    // 止めた QR（token_hash が NULL）でも、同じ現場 × 店には 2 枚目を作れない
    expect(fn () => DB::table('site_qrs')->insert([...$this->qr, 'site_id' => $siteA, 'kitchen_id' => $kitchenA, 'token_hash' => null]))
        ->toThrow(QueryException::class, 'site_qrs_site_id_kitchen_id_unique');

    expect(DB::table('site_qrs')->count())->toBe(3);
});

it('token_hash は大文字と小文字を分けて比べ、同じ値は断り、NULL（止めた QR）は重なってよい', function (): void {
    $siteId = DB::table('sites')->insertGetId($this->site);
    $kitchens = [];
    for ($i = 0; $i < 4; $i++) {
        $kitchens[] = DB::table('kitchens')->insertGetId(SchemaAssertions::KITCHEN_PREVIOUS_ROW);
    }

    DB::table('site_qrs')->insert([...$this->qr, 'site_id' => $siteId, 'kitchen_id' => $kitchens[0]]);
    DB::table('site_qrs')->insert([...$this->qr, 'site_id' => $siteId, 'kitchen_id' => $kitchens[1], 'token_hash' => str_repeat('A', 64)]);

    expect(DB::table('site_qrs')->where('token_hash', str_repeat('a', 64))->count())->toBe(1)
        ->and(DB::table('site_qrs')->where('token_hash', str_repeat('A', 64))->count())->toBe(1);

    expect(fn () => DB::table('site_qrs')->insert([...$this->qr, 'site_id' => $siteId, 'kitchen_id' => $kitchens[2]]))
        ->toThrow(QueryException::class, 'site_qrs_token_hash_unique');

    DB::table('site_qrs')->insert([...$this->qr, 'site_id' => $siteId, 'kitchen_id' => $kitchens[2], 'token_hash' => null]);
    DB::table('site_qrs')->insert([...$this->qr, 'site_id' => $siteId, 'kitchen_id' => $kitchens[3], 'token_hash' => null]);

    expect(DB::table('site_qrs')->whereNull('token_hash')->count())->toBe(2);
});
