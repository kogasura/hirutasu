<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

// 流す順（migration のファイル => 表）。消すときは逆の順
dataset('menu migrations', [
    '4 本' => [SchemaAssertions::MENU_MIGRATIONS],
]);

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

    $this->closure = [
        'kitchen_id' => $this->kitchenA,
        'date' => '2026-12-31',
        'created_at' => '2026-12-04 00:00:00.000000',
    ];
});

it('menu_items の列・索引・外部キー・CHECK は決めた形で、tax_category は utf8mb4_0900_bin', function (): void {
    expect(SchemaAssertions::columnTypes('menu_items'))->toBe([
        'id' => 'bigint unsigned not null',
        'kitchen_id' => 'bigint unsigned not null',
        'name' => 'varchar(100) not null',
        'unit_price' => 'int unsigned not null',
        'tax_category' => 'varchar(20) not null',
        'is_daily' => 'tinyint(1) not null',
        'is_resting' => 'tinyint(1) not null',
        'sort_order' => 'int not null',
        'deleted_at' => 'datetime(6) null',
        'created_at' => 'datetime(6) not null',
        'updated_at' => 'datetime(6) not null',
    ]);

    expect(SchemaAssertions::collation('menu_items', 'tax_category'))->toBe('utf8mb4_0900_bin');

    // kitchen_id の外部キーは (kitchen_id, deleted_at, sort_order) の索引を使う
    expect(SchemaAssertions::indexes('menu_items'))->toBe([
        'menu_items_id_kitchen_id_unique' => [['id', 'kitchen_id'], true],
        'menu_items_kitchen_id_deleted_at_sort_order_index' => [['kitchen_id', 'deleted_at', 'sort_order'], false],
        'primary' => [['id'], true],
    ]);

    expect(SchemaAssertions::foreignKeys('menu_items'))->toBe([
        ['menu_items_kitchen_id_foreign', ['kitchen_id'], 'kitchens', ['id'], 'restrict', 'restrict'],
    ]);

    expect(SchemaAssertions::checkConstraints('menu_items'))->toBe([
        'menu_items_tax_category_check',
        'menu_items_unit_price_check',
    ]);

    // 税の区分の既定は飲食料品・日替わりでも休みでもない・並びは 0・消していない
    $row = (array) DB::table('menu_items')->where('id', $this->itemA)
        ->first(['tax_category', 'is_daily', 'is_resting', 'sort_order', 'deleted_at']);
    expect($row)->toBe(['tax_category' => 'REDUCED', 'is_daily' => 0, 'is_resting' => 0, 'sort_order' => 0, 'deleted_at' => null]);
});

it('menu_item_images の列・索引・外部キー・CHECK は決めた形で、public_key は ascii_bin', function (): void {
    expect(SchemaAssertions::columnTypes('menu_item_images'))->toBe([
        'id' => 'bigint unsigned not null',
        'menu_item_id' => 'bigint unsigned not null',
        'kitchen_id' => 'bigint unsigned not null',
        'public_key' => 'char(32) not null',
        'content_type' => 'varchar(20) not null',
        'byte_size' => 'int unsigned not null',
        'disabled_at' => 'datetime(6) null',
        'created_at' => 'datetime(6) not null',
        'updated_at' => 'datetime(6) not null',
    ]);

    expect(SchemaAssertions::collation('menu_item_images', 'public_key'))->toBe('ascii_bin')
        ->and(SchemaAssertions::collation('menu_item_images', 'content_type'))->toBe('utf8mb4_0900_bin');

    // 複合 FK の索引は MySQL が作る（一意 menu_item_id では足りない）
    expect(SchemaAssertions::indexes('menu_item_images'))->toBe([
        'menu_item_images_menu_item_id_kitchen_id_foreign' => [['menu_item_id', 'kitchen_id'], false],
        'menu_item_images_menu_item_id_unique' => [['menu_item_id'], true],
        'menu_item_images_public_key_unique' => [['public_key'], true],
        'primary' => [['id'], true],
    ]);

    expect(SchemaAssertions::foreignKeys('menu_item_images'))->toBe([
        ['menu_item_images_menu_item_id_kitchen_id_foreign', ['menu_item_id', 'kitchen_id'], 'menu_items', ['id', 'kitchen_id'], 'restrict', 'restrict'],
    ]);

    expect(SchemaAssertions::checkConstraints('menu_item_images'))->toBe([
        'menu_item_images_byte_size_check',
        'menu_item_images_content_type_check',
    ]);
});

it('daily_menus の列・索引・外部キーは決めた形で、service_date は DATE', function (): void {
    expect(SchemaAssertions::columnTypes('daily_menus'))->toBe([
        'id' => 'bigint unsigned not null',
        'menu_item_id' => 'bigint unsigned not null',
        'kitchen_id' => 'bigint unsigned not null',
        'service_date' => 'date not null',
        'name' => 'varchar(100) not null',
        'created_at' => 'datetime(6) not null',
        'updated_at' => 'datetime(6) not null',
    ]);

    expect(SchemaAssertions::indexes('daily_menus'))->toBe([
        'daily_menus_kitchen_id_service_date_index' => [['kitchen_id', 'service_date'], false],
        'daily_menus_menu_item_id_kitchen_id_foreign' => [['menu_item_id', 'kitchen_id'], false],
        'daily_menus_menu_item_id_service_date_unique' => [['menu_item_id', 'service_date'], true],
        'primary' => [['id'], true],
    ]);

    expect(SchemaAssertions::foreignKeys('daily_menus'))->toBe([
        ['daily_menus_menu_item_id_kitchen_id_foreign', ['menu_item_id', 'kitchen_id'], 'menu_items', ['id', 'kitchen_id'], 'restrict', 'restrict'],
    ]);

    expect(SchemaAssertions::checkConstraints('daily_menus'))->toBe([]);
});

it('kitchen_closures の列・索引・外部キーは決めた形で、updated_at を持たない', function (): void {
    expect(SchemaAssertions::columnTypes('kitchen_closures'))->toBe([
        'id' => 'bigint unsigned not null',
        'kitchen_id' => 'bigint unsigned not null',
        'date' => 'date not null',
        // 日ごとの例外の向き（D-63・2026_12_07_000002 で足した）
        'is_open' => 'tinyint(1) not null',
        'created_at' => 'datetime(6) not null',
    ]);

    // kitchen_id の外部キーは一意 (kitchen_id, date) を使う
    expect(SchemaAssertions::indexes('kitchen_closures'))->toBe([
        'kitchen_closures_kitchen_id_date_unique' => [['kitchen_id', 'date'], true],
        'primary' => [['id'], true],
    ]);

    expect(SchemaAssertions::foreignKeys('kitchen_closures'))->toBe([
        ['kitchen_closures_kitchen_id_foreign', ['kitchen_id'], 'kitchens', ['id'], 'restrict', 'restrict'],
    ]);

    expect(SchemaAssertions::checkConstraints('kitchen_closures'))->toBe([]);
});

it('CHECK は範囲の中の値を通す', function (string $table, array $row): void {
    $base = $table === 'menu_items' ? $this->item : $this->image;
    $id = DB::table($table)->insertGetId([...$base, ...$row]);

    expect((array) DB::table($table)->where('id', $id)->first(array_keys($row)))->toBe($row);
})->with([
    '単価 0' => ['menu_items', ['unit_price' => 0]],
    '単価 100000' => ['menu_items', ['unit_price' => 100000]],
    'REDUCED' => ['menu_items', ['tax_category' => 'REDUCED']],
    'STANDARD' => ['menu_items', ['tax_category' => 'STANDARD']],
    'image/jpeg' => ['menu_item_images', ['content_type' => 'image/jpeg']],
    'image/png' => ['menu_item_images', ['content_type' => 'image/png']],
    'image/webp' => ['menu_item_images', ['content_type' => 'image/webp']],
    '大きさ 1' => ['menu_item_images', ['byte_size' => 1]],
    '大きさ 1048576' => ['menu_item_images', ['byte_size' => 1048576]],
]);

it('CHECK は範囲の外の値を断る', function (string $table, array $row, string $check): void {
    $base = $table === 'menu_items' ? $this->item : $this->image;

    expect(fn () => DB::table($table)->insert([...$base, ...$row]))
        ->toThrow(QueryException::class, $check);
})->with([
    '単価 -1' => ['menu_items', ['unit_price' => -1], "Out of range value for column 'unit_price'"],
    '単価 100001' => ['menu_items', ['unit_price' => 100001], 'menu_items_unit_price_check'],
    'tax_category の外の値' => ['menu_items', ['tax_category' => 'ALCOHOL'], 'menu_items_tax_category_check'],
    'tax_category が空' => ['menu_items', ['tax_category' => ''], 'menu_items_tax_category_check'],
    'tax_category が小文字' => ['menu_items', ['tax_category' => 'reduced'], 'menu_items_tax_category_check'],
    'tax_category の後ろに空白' => ['menu_items', ['tax_category' => 'REDUCED '], 'menu_items_tax_category_check'],
    'content_type が gif' => ['menu_item_images', ['content_type' => 'image/gif'], 'menu_item_images_content_type_check'],
    'content_type が大文字' => ['menu_item_images', ['content_type' => 'IMAGE/JPEG'], 'menu_item_images_content_type_check'],
    '大きさ 0' => ['menu_item_images', ['byte_size' => 0], 'menu_item_images_byte_size_check'],
    '大きさ 1048577' => ['menu_item_images', ['byte_size' => 1048577], 'menu_item_images_byte_size_check'],
]);

it('CHECK は書き換えでも効く', function (): void {
    expect(fn () => DB::table('menu_items')->where('id', $this->itemA)->update(['unit_price' => 100001]))
        ->toThrow(QueryException::class, 'menu_items_unit_price_check');
});

it('写真は 1 品目 1 枚で、別の品目には付けられる', function (): void {
    $other = DB::table('menu_items')->insertGetId($this->item);

    DB::table('menu_item_images')->insert($this->image);
    DB::table('menu_item_images')->insert([...$this->image, 'menu_item_id' => $other, 'public_key' => str_repeat('b', 32)]);

    expect(fn () => DB::table('menu_item_images')->insert([...$this->image, 'public_key' => str_repeat('c', 32)]))
        ->toThrow(QueryException::class, 'menu_item_images_menu_item_id_unique');

    expect(DB::table('menu_item_images')->count())->toBe(2);
});

it('public_key は大文字と小文字を分けて比べ、同じ値は断る', function (): void {
    $items = [];
    for ($i = 0; $i < 2; $i++) {
        $items[] = DB::table('menu_items')->insertGetId($this->item);
    }

    DB::table('menu_item_images')->insert($this->image);
    DB::table('menu_item_images')->insert([...$this->image, 'menu_item_id' => $items[0], 'public_key' => str_repeat('A', 32)]);

    expect(DB::table('menu_item_images')->where('public_key', str_repeat('a', 32))->count())->toBe(1)
        ->and(DB::table('menu_item_images')->where('public_key', str_repeat('A', 32))->count())->toBe(1);

    expect(fn () => DB::table('menu_item_images')->insert([...$this->image, 'menu_item_id' => $items[1]]))
        ->toThrow(QueryException::class, 'menu_item_images_public_key_unique');
});

it('日替わりは枠 × 日に 1 つで、同じ枠の別の日・同じ日の別の枠には入れられる', function (): void {
    $otherSlot = DB::table('menu_items')->insertGetId([...$this->item, 'is_daily' => true]);

    DB::table('daily_menus')->insert($this->daily);
    DB::table('daily_menus')->insert([...$this->daily, 'service_date' => '2026-12-11']);
    DB::table('daily_menus')->insert([...$this->daily, 'menu_item_id' => $otherSlot]);

    expect(fn () => DB::table('daily_menus')->insert([...$this->daily, 'name' => '別の品名']))
        ->toThrow(QueryException::class, 'daily_menus_menu_item_id_service_date_unique');

    expect(DB::table('daily_menus')->count())->toBe(3);
});

it('休業日は店 × 日に 1 つで、別の店の同じ日には入れられる', function (): void {
    DB::table('kitchen_closures')->insert($this->closure);
    DB::table('kitchen_closures')->insert([...$this->closure, 'kitchen_id' => $this->kitchenB]);

    expect(fn () => DB::table('kitchen_closures')->insert($this->closure))
        ->toThrow(QueryException::class, 'kitchen_closures_kitchen_id_date_unique');

    expect(DB::table('kitchen_closures')->count())->toBe(2);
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

it('menu_items・kitchen_closures は無い店を指せず、休業日のある店は消せない', function (): void {
    $missingKitchenId = (int) DB::table('kitchens')->max('id') + 1;

    expect(fn () => DB::table('menu_items')->insert([...$this->item, 'kitchen_id' => $missingKitchenId]))
        ->toThrow(QueryException::class, 'menu_items_kitchen_id_foreign');
    expect(fn () => DB::table('kitchen_closures')->insert([...$this->closure, 'kitchen_id' => $missingKitchenId]))
        ->toThrow(QueryException::class, 'kitchen_closures_kitchen_id_foreign');

    DB::table('kitchen_closures')->insert([...$this->closure, 'kitchen_id' => $this->kitchenB]);

    expect(fn () => DB::table('kitchens')->where('id', $this->kitchenB)->delete())
        ->toThrow(QueryException::class, 'kitchen_closures_kitchen_id_foreign');
});

/*
| ここから下は DDL を流す。DDL がトランザクションを確定させると、RefreshDatabase は次のテストの前に migrate:fresh を流し直す。
| finally の up は、同じテストの中で後の検査を続けるための物。
| order_lines が menu_items を指すので、表を消す試験は先に注文の表を外し、最後に戻す。
*/

it('4 本の migration は 2 回流しても落ちない', function (array $files): void {
    try {
        SchemaAssertions::dropOrderTables();

        foreach (array_reverse($files, true) as $file => $table) {
            SchemaAssertions::loadMigration($file)->down();
            expect(Schema::hasTable($table))->toBeFalse();
        }

        foreach (array_keys($files) as $file) {
            SchemaAssertions::loadMigration($file)->up();
        }
        $before = array_map(SchemaAssertions::snapshot(...), $files);

        foreach (array_keys($files) as $file) {
            SchemaAssertions::loadMigration($file)->up();
        }

        expect(array_map(SchemaAssertions::snapshot(...), $files))->toBe($before);
    } finally {
        foreach (array_keys($files) as $file) {
            SchemaAssertions::loadMigration($file)->up();
        }
        SchemaAssertions::restoreOrderTables();
    }
})->with('menu migrations');

it('migration は、途中で落ちて索引・外部キー・CHECK が無い表に、やり直しで足す', function (array $files): void {
    $before = array_map(SchemaAssertions::snapshot(...), $files);

    try {
        foreach (['menu_items', 'menu_item_images'] as $table) {
            foreach (SchemaAssertions::checkConstraints($table) as $check) {
                DB::statement('ALTER TABLE '.$table.' DROP CONSTRAINT '.$check);
            }
        }

        // 複合 FK の相手（一意 (id, kitchen_id)）と、外部キーが使う索引は、外部キーを先に外す
        Schema::table('menu_item_images', function ($table): void {
            $table->dropForeign('menu_item_images_menu_item_id_kitchen_id_foreign');
        });
        Schema::table('daily_menus', function ($table): void {
            $table->dropForeign('daily_menus_menu_item_id_kitchen_id_foreign');
        });
        Schema::table('kitchen_closures', function ($table): void {
            $table->dropForeign('kitchen_closures_kitchen_id_foreign');
        });
        Schema::table('menu_items', function ($table): void {
            $table->dropForeign('menu_items_kitchen_id_foreign');
        });
        Schema::table('menu_items', function ($table): void {
            $table->dropUnique('menu_items_id_kitchen_id_unique');
            $table->dropIndex('menu_items_kitchen_id_deleted_at_sort_order_index');
        });
        // 外部キーのために MySQL が作った索引も外す（やり直しで同じ名前で作り直される）
        Schema::table('menu_item_images', function ($table): void {
            $table->dropIndex('menu_item_images_menu_item_id_kitchen_id_foreign');
            $table->dropUnique('menu_item_images_menu_item_id_unique');
            $table->dropUnique('menu_item_images_public_key_unique');
        });
        Schema::table('daily_menus', function ($table): void {
            $table->dropIndex('daily_menus_menu_item_id_kitchen_id_foreign');
            $table->dropUnique('daily_menus_menu_item_id_service_date_unique');
            $table->dropIndex('daily_menus_kitchen_id_service_date_index');
        });
        Schema::table('kitchen_closures', function ($table): void {
            $table->dropUnique('kitchen_closures_kitchen_id_date_unique');
        });

        foreach ($files as $table) {
            expect(SchemaAssertions::indexes($table))->toBe(['primary' => [['id'], true]])
                ->and(Schema::getForeignKeys($table))->toBe([])
                ->and(SchemaAssertions::checkConstraints($table))->toBe([]);
        }

        foreach (array_keys($files) as $file) {
            SchemaAssertions::loadMigration($file)->up();
        }

        expect(array_map(SchemaAssertions::snapshot(...), $files))->toBe($before);
    } finally {
        foreach (array_keys($files) as $file) {
            SchemaAssertions::loadMigration($file)->up();
        }
    }
})->with('menu migrations');
