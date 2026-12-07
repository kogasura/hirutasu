<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

/*
| メニューの表（設計書 §10-3）。店 A の品目に、店 B の物を付けられないこと（複合 FK）を確かめる。
*/

beforeEach(function (): void {
    $this->kitchenA = DB::table('kitchens')->insertGetId(SchemaAssertions::KITCHEN_PREVIOUS_ROW);
    $this->kitchenB = DB::table('kitchens')->insertGetId(SchemaAssertions::KITCHEN_PREVIOUS_ROW);

    $this->item = [
        'kitchen_id' => $this->kitchenA,
        'name' => '唐揚げ弁当',
        'unit_price' => 600,
        'created_at' => '2026-12-04 00:00:00.000000',
        'updated_at' => '2026-12-04 00:00:00.000000',
    ];

    // 店 A の品目と、店 A の日替わりの枠
    $this->itemA = DB::table('menu_items')->insertGetId($this->item);
    $this->slotA = DB::table('menu_items')->insertGetId([...$this->item, 'is_daily' => true]);

    // 店 A の品目の写真
    $this->image = [
        'menu_item_id' => $this->itemA,
        'kitchen_id' => $this->kitchenA,
        'public_key' => str_repeat('a', 32),
        'content_type' => 'image/jpeg',
        'byte_size' => 102400,
        'created_at' => '2026-12-04 00:00:00.000000',
        'updated_at' => '2026-12-04 00:00:00.000000',
    ];

    // 店 A の枠の日替わり
    $this->daily = [
        'menu_item_id' => $this->slotA,
        'kitchen_id' => $this->kitchenA,
        'service_date' => '2026-12-10',
        'name' => '鮭弁当',
        'created_at' => '2026-12-04 00:00:00.000000',
        'updated_at' => '2026-12-04 00:00:00.000000',
    ];
});

it('店 A の品目に、店 B の kitchen_id で写真・日替わりを作れない', function (string $table): void {
    $row = $table === 'menu_item_images' ? $this->image : $this->daily;

    expect(fn () => DB::table($table)->insert([...$row, 'kitchen_id' => $this->kitchenB]))
        ->toThrow(QueryException::class, $table.'_menu_item_id_kitchen_id_foreign');

    expect(DB::table($table)->count())->toBe(0);
})->with(['menu_item_images', 'daily_menus']);

it('写真・日替わりのある品目は消せず、店を付け替えられず、品目のある店は消せない', function (): void {
    DB::table('menu_item_images')->insert($this->image);
    DB::table('daily_menus')->insert($this->daily);

    expect(fn () => DB::table('menu_items')->where('id', $this->itemA)->delete())
        ->toThrow(QueryException::class, 'menu_item_images_menu_item_id_kitchen_id_foreign');
    expect(fn () => DB::table('menu_items')->where('id', $this->slotA)->delete())
        ->toThrow(QueryException::class, 'daily_menus_menu_item_id_kitchen_id_foreign');
    // 品目の店を書き換えて、写真と日替わりを別の店に付け替えることもできない
    expect(fn () => DB::table('menu_items')->where('id', $this->itemA)->update(['kitchen_id' => $this->kitchenB]))
        ->toThrow(QueryException::class, 'menu_item_images_menu_item_id_kitchen_id_foreign');
    expect(fn () => DB::table('kitchens')->where('id', $this->kitchenA)->delete())
        ->toThrow(QueryException::class, 'menu_items_kitchen_id_foreign');
});
