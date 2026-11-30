<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

// 流す順（migration のファイル => 表）。消すときは逆の順（site_qrs が sites を指す）
dataset('ops migrations', [
    '3 本' => [[
        '2026_12_03_000001_create_sites_table.php' => 'sites',
        '2026_12_03_000002_create_site_qrs_table.php' => 'site_qrs',
        '2026_12_03_000003_create_sellers_table.php' => 'sellers',
    ]],
]);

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

    $this->seller = [
        'trade_name' => '昼タス',
        'address_mode' => 'ON_REQUEST',
        'email' => 'ops@example.jp',
        'valid_from' => '2026-12-03 00:00:00.000000',
        'created_at' => '2026-12-03 00:00:00.000000',
    ];
});

it('sites の列・索引・CHECK は決めた形', function (): void {
    expect(SchemaAssertions::columnTypes('sites'))->toBe([
        'id' => 'bigint unsigned not null',
        'name' => 'varchar(100) not null',
        'prefecture' => 'tinyint unsigned not null',
        'address' => 'varchar(255) not null',
        'delivery_note' => 'text null',
        'markup' => 'int unsigned not null',
        'stopped_at' => 'datetime(6) null',
        'created_at' => 'datetime(6) not null',
        'updated_at' => 'datetime(6) not null',
    ]);

    expect(SchemaAssertions::indexes('sites'))->toBe([
        'primary' => [['id'], true],
    ]);

    expect(SchemaAssertions::checkConstraints('sites'))->toBe([
        'sites_markup_check',
        'sites_prefecture_check',
    ]);

    // 加算額の既定は 0・申し送りと止めた時刻は NULL
    $id = DB::table('sites')->insertGetId($this->site);
    $row = (array) DB::table('sites')->where('id', $id)->first(['markup', 'delivery_note', 'stopped_at']);
    expect($row)->toBe(['markup' => 0, 'delivery_note' => null, 'stopped_at' => null]);
});

it('site_qrs の列・索引・外部キーは決めた形で、token_hash は ascii_bin', function (): void {
    expect(SchemaAssertions::columnTypes('site_qrs'))->toBe([
        'id' => 'bigint unsigned not null',
        'site_id' => 'bigint unsigned not null',
        'kitchen_id' => 'bigint unsigned not null',
        'token_hash' => 'char(64) null',
        'issued_at' => 'datetime(6) null',
        'created_at' => 'datetime(6) not null',
        'updated_at' => 'datetime(6) not null',
    ]);

    $tokenHash = collect(Schema::getColumns('site_qrs'))->firstWhere('name', 'token_hash');
    expect($tokenHash['collation'] ?? null)->toBe('ascii_bin');

    // site_id の外部キーは一意 (site_id, kitchen_id) を使う。kitchen_id の外部キーは自分の索引を持つ
    expect(SchemaAssertions::indexes('site_qrs'))->toBe([
        'primary' => [['id'], true],
        'site_qrs_kitchen_id_foreign' => [['kitchen_id'], false],
        'site_qrs_site_id_kitchen_id_unique' => [['site_id', 'kitchen_id'], true],
        'site_qrs_token_hash_unique' => [['token_hash'], true],
    ]);

    $foreignKeys = collect(Schema::getForeignKeys('site_qrs'))
        ->map(fn (array $key): array => [
            $key['name'], $key['columns'], $key['foreign_table'], $key['foreign_columns'], $key['on_delete'], $key['on_update'],
        ])
        ->sortBy(fn (array $key): string => $key[0])
        ->values()
        ->all();

    expect($foreignKeys)->toBe([
        ['site_qrs_kitchen_id_foreign', ['kitchen_id'], 'kitchens', ['id'], 'restrict', 'restrict'],
        ['site_qrs_site_id_foreign', ['site_id'], 'sites', ['id'], 'restrict', 'restrict'],
    ]);

    expect(SchemaAssertions::checkConstraints('site_qrs'))->toBe([]);
});

it('sellers の列・索引・CHECK は決めた形で、updated_at を持たない', function (): void {
    expect(SchemaAssertions::columnTypes('sellers'))->toBe([
        'id' => 'bigint unsigned not null',
        'legal_name' => 'varchar(100) null',
        'trade_name' => 'varchar(100) not null',
        'supervisor_name' => 'varchar(100) null',
        'representative_name' => 'varchar(100) null',
        'address_mode' => 'varchar(20) not null',
        'notice_address' => 'varchar(255) null',
        'notice_phone' => 'varchar(20) null',
        'email' => 'varchar(254) not null',
        'invoice_registration_no' => 'varchar(20) null',
        'stripe_account_id' => 'varchar(255) null',
        'valid_from' => 'datetime(6) not null',
        'created_at' => 'datetime(6) not null',
    ]);

    $addressMode = collect(Schema::getColumns('sellers'))->firstWhere('name', 'address_mode');
    expect($addressMode['collation'] ?? null)->toBe('utf8mb4_0900_bin');

    expect(SchemaAssertions::indexes('sellers'))->toBe([
        'primary' => [['id'], true],
        'sellers_valid_from_index' => [['valid_from'], false],
    ]);

    expect(SchemaAssertions::checkConstraints('sellers'))->toBe(['sellers_address_mode_check']);

    // トライアルの版（屋号とメールだけ）で作れる
    DB::table('sellers')->insert($this->seller);
    expect(DB::table('sellers')->count())->toBe(1);
});

it('CHECK は範囲の中の値を通す', function (string $table, array $row): void {
    $base = $table === 'sites' ? $this->site : $this->seller;
    $id = DB::table($table)->insertGetId([...$base, ...$row]);

    expect((array) DB::table($table)->where('id', $id)->first(array_keys($row)))->toBe($row);
})->with([
    '加算額 0' => ['sites', ['markup' => 0]],
    '加算額 10000' => ['sites', ['markup' => 10000]],
    '北海道（1）' => ['sites', ['prefecture' => 1]],
    '沖縄（47）' => ['sites', ['prefecture' => 47]],
    'SHOWN' => ['sellers', ['address_mode' => 'SHOWN']],
    'ON_REQUEST' => ['sellers', ['address_mode' => 'ON_REQUEST']],
]);

it('CHECK は範囲の外の値を断る', function (string $table, array $row, string $check): void {
    $base = $table === 'sites' ? $this->site : $this->seller;

    expect(fn () => DB::table($table)->insert([...$base, ...$row]))
        ->toThrow(QueryException::class, $check);
})->with([
    '加算額 10001' => ['sites', ['markup' => 10001], 'sites_markup_check'],
    'prefecture が 0' => ['sites', ['prefecture' => 0], 'sites_prefecture_check'],
    'prefecture が 48' => ['sites', ['prefecture' => 48], 'sites_prefecture_check'],
    'address_mode の外の値' => ['sellers', ['address_mode' => 'HIDDEN'], 'sellers_address_mode_check'],
    'address_mode が空' => ['sellers', ['address_mode' => ''], 'sellers_address_mode_check'],
    'address_mode が小文字' => ['sellers', ['address_mode' => 'shown'], 'sellers_address_mode_check'],
    'address_mode の後ろに空白' => ['sellers', ['address_mode' => 'SHOWN '], 'sellers_address_mode_check'],
]);

it('CHECK は書き換えでも効く', function (): void {
    $id = DB::table('sites')->insertGetId($this->site);

    expect(fn () => DB::table('sites')->where('id', $id)->update(['markup' => 10001]))
        ->toThrow(QueryException::class, 'sites_markup_check');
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

it('site_qrs は無い現場・無い店を指せず、QR のある現場と店は消せない', function (): void {
    $siteId = DB::table('sites')->insertGetId($this->site);
    $kitchenId = DB::table('kitchens')->insertGetId(SchemaAssertions::KITCHEN_PREVIOUS_ROW);
    $missingSiteId = (int) DB::table('sites')->max('id') + 1;
    $missingKitchenId = (int) DB::table('kitchens')->max('id') + 1;

    expect(fn () => DB::table('site_qrs')->insert([...$this->qr, 'site_id' => $missingSiteId, 'kitchen_id' => $kitchenId]))
        ->toThrow(QueryException::class, 'site_qrs_site_id_foreign');
    expect(fn () => DB::table('site_qrs')->insert([...$this->qr, 'site_id' => $siteId, 'kitchen_id' => $missingKitchenId]))
        ->toThrow(QueryException::class, 'site_qrs_kitchen_id_foreign');

    DB::table('site_qrs')->insert([...$this->qr, 'site_id' => $siteId, 'kitchen_id' => $kitchenId]);

    expect(fn () => DB::table('sites')->where('id', $siteId)->delete())
        ->toThrow(QueryException::class, 'site_qrs_site_id_foreign');
    expect(fn () => DB::table('kitchens')->where('id', $kitchenId)->delete())
        ->toThrow(QueryException::class, 'site_qrs_kitchen_id_foreign');
});

/*
| ここから下は DDL を流す。DDL がトランザクションを確定させると、RefreshDatabase は次のテストの前に migrate:fresh を流し直す。
| finally の up は、同じテストの中で後の検査を続けるための物。
| orders が site_qrs(site_id, kitchen_id) と sellers を指すので、先に注文の表を外し、最後に戻す。
*/

it('3 本の migration は 2 回流しても落ちない', function (array $files): void {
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
})->with('ops migrations');

it('migration は、途中で落ちて索引・外部キー・CHECK が無い表に、やり直しで足す', function (array $files): void {
    $before = array_map(SchemaAssertions::snapshot(...), $files);

    try {
        SchemaAssertions::dropOrderTables();

        foreach (['sites', 'sellers'] as $table) {
            foreach (SchemaAssertions::checkConstraints($table) as $check) {
                DB::statement('ALTER TABLE '.$table.' DROP CONSTRAINT '.$check);
            }
        }

        // 一意 (site_id, kitchen_id) は site_id の外部キーが使うので、外部キーを先に外す
        Schema::table('site_qrs', function ($table): void {
            $table->dropForeign('site_qrs_site_id_foreign');
            $table->dropForeign('site_qrs_kitchen_id_foreign');
        });
        Schema::table('site_qrs', function ($table): void {
            $table->dropUnique('site_qrs_site_id_kitchen_id_unique');
            $table->dropUnique('site_qrs_token_hash_unique');
        });
        Schema::table('sellers', function ($table): void {
            $table->dropIndex('sellers_valid_from_index');
        });

        expect(SchemaAssertions::checkConstraints('sites'))->toBe([])
            ->and(SchemaAssertions::checkConstraints('sellers'))->toBe([])
            ->and(Schema::getForeignKeys('site_qrs'))->toBe([]);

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
})->with('ops migrations');
