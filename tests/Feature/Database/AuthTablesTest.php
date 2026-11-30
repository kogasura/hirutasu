<?php

declare(strict_types=1);

use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

// 流す順（migration のファイル => 表）。消すときは逆の順（kitchen_accounts が kitchens を指す）
dataset('auth migrations', [
    '6 本' => [[
        '2026_12_01_000001_create_kitchens_table.php' => 'kitchens',
        '2026_12_01_000002_create_kitchen_accounts_table.php' => 'kitchen_accounts',
        '2026_12_01_000003_create_kitchen_signups_table.php' => 'kitchen_signups',
        '2026_12_01_000004_create_operators_table.php' => 'operators',
        '2026_12_01_000005_create_operator_invites_table.php' => 'operator_invites',
        '2026_12_01_000006_create_operator_password_reset_tokens_table.php' => 'operator_password_reset_tokens',
    ]],
]);

beforeEach(function (): void {
    $this->kitchen = SchemaAssertions::KITCHEN_PREVIOUS_ROW;

    $this->account = [
        'password' => 'hashed',
        'consent_version' => '2026-12-01',
        'consent_at' => '2026-12-01 00:00:00.000000',
        'created_at' => '2026-12-01 00:00:00.000000',
        'updated_at' => '2026-12-01 00:00:00.000000',
    ];

    $this->signup = [
        'email' => 'owner@example.jp',
        'token_hash' => str_repeat('a', 64),
        'consent_version' => '2026-12-01',
        'consent_at' => '2026-12-01 00:00:00.000000',
        'expires_at' => '2026-12-02 00:00:00.000000',
        'created_at' => '2026-12-01 00:00:00.000000',
    ];
});

it('kitchens の列・索引・CHECK は決めた形', function (): void {
    // この migration が作る列だけを比べる。後から足した列は KitchenColumnsTest が見る
    $columns = [
        'id' => 'bigint unsigned not null',
        'name' => 'varchar(100) not null',
        'status' => 'varchar(20) not null',
        'approved_via' => 'varchar(10) null',
        'published_at' => 'datetime(6) null',
        'suspended_at' => 'datetime(6) null',
        'notify_email' => 'varchar(254) not null',
        'deleted_at' => 'datetime(6) null',
        'created_at' => 'datetime(6) not null',
        'updated_at' => 'datetime(6) not null',
    ];
    expect(array_intersect_key(SchemaAssertions::columnTypes('kitchens'), $columns))->toBe($columns);

    // 大文字と小文字・後ろの空白を CHECK が見分ける照合
    $collations = collect(Schema::getColumns('kitchens'))
        ->whereIn('name', ['status', 'approved_via'])
        ->mapWithKeys(fn (array $column): array => [$column['name'] => $column['collation']])
        ->all();
    expect($collations)->toBe([
        'status' => 'utf8mb4_0900_bin',
        'approved_via' => 'utf8mb4_0900_bin',
    ]);

    // 名前と状態は既定の値で作れる（店名は空・DRAFT）
    $id = DB::table('kitchens')->insertGetId($this->kitchen);
    $row = DB::table('kitchens')->where('id', $id)->first();
    expect($row?->name)->toBe('')
        ->and($row?->status)->toBe('DRAFT');

    expect(SchemaAssertions::indexes('kitchens'))->toBe([
        'kitchens_status_index' => [['status'], false],
        'primary' => [['id'], true],
    ]);

    expect(SchemaAssertions::checkConstraints('kitchens'))->toBe([
        'kitchens_approved_status_check',
        'kitchens_approved_via_check',
        'kitchens_business_weekdays_check',
        'kitchens_prefecture_check',
        'kitchens_published_status_check',
        'kitchens_status_check',
        'kitchens_suspended_check',
    ]);
});

it('kitchen_accounts の列・索引・外部キーは決めた形', function (): void {
    expect(SchemaAssertions::columnTypes('kitchen_accounts'))->toBe([
        'id' => 'bigint unsigned not null',
        'kitchen_id' => 'bigint unsigned not null',
        'email' => 'varchar(254) not null',
        'password' => 'varchar(255) not null',
        'owner_name_enc' => 'text null',
        'owner_phone_enc' => 'text null',
        'remember_token' => 'varchar(100) null',
        'login_version' => 'int unsigned not null',
        'consent_version' => 'varchar(20) not null',
        'consent_at' => 'datetime(6) not null',
        'disabled_at' => 'datetime(6) null',
        'deleted_at' => 'datetime(6) null',
        'last_login_at' => 'datetime(6) null',
        'created_at' => 'datetime(6) not null',
        'updated_at' => 'datetime(6) not null',
        'active_kitchen_key' => 'bigint unsigned null',
        'active_email_key' => 'varchar(254) null',
    ]);

    $generated = collect(Schema::getColumns('kitchen_accounts'))
        ->whereNotNull('generation')
        ->mapWithKeys(fn (array $column): array => [$column['name'] => $column['generation']['type'] ?? null])
        ->all();

    expect($generated)->toBe([
        'active_kitchen_key' => 'stored',
        'active_email_key' => 'stored',
    ]);

    expect(SchemaAssertions::indexes('kitchen_accounts'))->toBe([
        'kitchen_accounts_active_email_key_unique' => [['active_email_key'], true],
        'kitchen_accounts_active_kitchen_key_unique' => [['active_kitchen_key'], true],
        'kitchen_accounts_email_index' => [['email'], false],
        'kitchen_accounts_kitchen_id_foreign' => [['kitchen_id'], false],
        'primary' => [['id'], true],
    ]);

    $foreignKeys = collect(Schema::getForeignKeys('kitchen_accounts'))
        ->map(fn (array $key): array => [
            $key['name'], $key['columns'], $key['foreign_table'], $key['foreign_columns'], $key['on_delete'], $key['on_update'],
        ])
        ->all();

    expect($foreignKeys)->toBe([
        ['kitchen_accounts_kitchen_id_foreign', ['kitchen_id'], 'kitchens', ['id'], 'restrict', 'restrict'],
    ]);

    expect(SchemaAssertions::checkConstraints('kitchen_accounts'))->toBe([]);
});

it('kitchen_signups の列・索引・CHECK は決めた形で、updated_at を持たない', function (): void {
    expect(SchemaAssertions::columnTypes('kitchen_signups'))->toBe([
        'id' => 'bigint unsigned not null',
        'email' => 'varchar(254) not null',
        'token_hash' => 'char(64) not null',
        'consent_version' => 'varchar(20) not null',
        'consent_at' => 'datetime(6) not null',
        'expires_at' => 'datetime(6) not null',
        'used_at' => 'datetime(6) null',
        'created_at' => 'datetime(6) not null',
    ]);

    $tokenHash = collect(Schema::getColumns('kitchen_signups'))->firstWhere('name', 'token_hash');
    expect($tokenHash['collation'] ?? null)->toBe('ascii_bin');

    expect(SchemaAssertions::indexes('kitchen_signups'))->toBe([
        'kitchen_signups_email_index' => [['email'], false],
        'kitchen_signups_expires_at_index' => [['expires_at'], false],
        'kitchen_signups_token_hash_unique' => [['token_hash'], true],
        'primary' => [['id'], true],
    ]);

    expect(SchemaAssertions::checkConstraints('kitchen_signups'))->toBe(['kitchen_signups_expires_check']);
});

it('operators の列・索引は決めた形で、email が一意', function (): void {
    expect(SchemaAssertions::columnTypes('operators'))->toBe([
        'id' => 'bigint unsigned not null',
        'email' => 'varchar(254) not null',
        'password' => 'varchar(255) not null',
        'password_set_at' => 'datetime(6) null',
        'disabled_at' => 'datetime(6) null',
        'last_login_at' => 'datetime(6) null',
        'remember_token' => 'varchar(100) null',
        'display_name' => 'varchar(50) not null',
        'created_at' => 'datetime(6) not null',
        'updated_at' => 'datetime(6) not null',
    ]);

    expect(SchemaAssertions::indexes('operators'))->toBe([
        'operators_email_unique' => [['email'], true],
        'primary' => [['id'], true],
    ]);
});

it('運営者の broker の表は Laravel の password_reset_tokens と同じ列で、email が主キー', function (string $table): void {
    expect(SchemaAssertions::columnTypes($table))->toBe([
        'email' => 'varchar(254) not null',
        'token' => 'varchar(255) not null',
        'created_at' => 'datetime(6) null',
    ]);

    $primary = collect(Schema::getIndexes($table))->firstWhere('primary', true);
    expect($primary['columns'] ?? null)->toBe(['email'])
        ->and(Schema::getIndexes($table))->toHaveCount(1);
})->with(['operator_invites', 'operator_password_reset_tokens']);

it('Laravel の DatabaseTokenRepository は broker の表に token を書いて、exists で引ける', function (string $table): void {
    $repository = new DatabaseTokenRepository(DB::connection(), app(Hasher::class), $table, 'test-hash-key', 3600, 60);
    $operator = new class implements CanResetPassword
    {
        public function getEmailForPasswordReset(): string
        {
            return 'operator@example.jp';
        }

        public function sendPasswordResetNotification(mixed $token): void {}
    };

    $token = $repository->create($operator);

    expect(DB::table($table)->where('email', 'operator@example.jp')->count())->toBe(1)
        ->and($repository->exists($operator, $token))->toBeTrue()
        ->and($repository->exists($operator, 'wrong-token'))->toBeFalse()
        ->and($repository->recentlyCreatedToken($operator))->toBeTrue();

    // created_at を読み直して期限を計れる（1 時間を過ぎたら引けない）
    $this->travel(3601)->seconds();

    expect($repository->exists($operator, $token))->toBeFalse();
})->with(['operator_invites', 'operator_password_reset_tokens']);

it('kitchens の CHECK は食い違いの無い状態を通す', function (array $row): void {
    $id = DB::table('kitchens')->insertGetId([...$this->kitchen, ...$row]);

    expect(DB::table('kitchens')->where('id', $id)->value('status'))->toBe($row['status'] ?? 'DRAFT');
})->with([
    'DRAFT' => [[]],
    'PENDING_REVIEW' => [['status' => 'PENDING_REVIEW']],
    'REJECTED' => [['status' => 'REJECTED']],
    'APPROVED（AUTO・公開）' => [['status' => 'APPROVED', 'approved_via' => 'AUTO', 'published_at' => '2026-12-01 01:00:00.000000']],
    'APPROVED（OPERATOR・非公開）' => [['status' => 'APPROVED', 'approved_via' => 'OPERATOR']],
    'SUSPENDED（公開のまま）' => [[
        'status' => 'SUSPENDED',
        'approved_via' => 'AUTO',
        'published_at' => '2026-12-01 01:00:00.000000',
        'suspended_at' => '2026-12-02 01:00:00.000000',
    ]],
]);

it('kitchens の CHECK は状態と時刻の食い違いを断る', function (array $row, string $check): void {
    expect(fn () => DB::table('kitchens')->insert([...$this->kitchen, ...$row]))
        ->toThrow(QueryException::class, $check);
})->with([
    'status の外の値' => [['status' => 'OPEN'], 'kitchens_status_check'],
    'status が空' => [['status' => ''], 'kitchens_status_check'],
    'status が小文字' => [['status' => 'approved'], 'kitchens_status_check'],
    'status の後ろに空白' => [['status' => 'DRAFT '], 'kitchens_status_check'],
    'approved_via の外の値' => [['status' => 'APPROVED', 'approved_via' => 'SELF'], 'kitchens_approved_via_check'],
    'approved_via が小文字' => [['status' => 'APPROVED', 'approved_via' => 'auto'], 'kitchens_approved_via_check'],
    'DRAFT のまま published_at' => [['published_at' => '2026-12-01 01:00:00.000000'], 'kitchens_published_status_check'],
    'REJECTED なのに published_at' => [
        ['status' => 'REJECTED', 'published_at' => '2026-12-01 01:00:00.000000'],
        'kitchens_published_status_check',
    ],
    'SUSPENDED なのに suspended_at が無い' => [['status' => 'SUSPENDED', 'approved_via' => 'AUTO'], 'kitchens_suspended_check'],
    'APPROVED なのに suspended_at がある' => [
        ['status' => 'APPROVED', 'approved_via' => 'AUTO', 'suspended_at' => '2026-12-02 01:00:00.000000'],
        'kitchens_suspended_check',
    ],
    'APPROVED なのに approved_via が無い' => [['status' => 'APPROVED'], 'kitchens_approved_status_check'],
    'SUSPENDED なのに approved_via が無い' => [
        ['status' => 'SUSPENDED', 'suspended_at' => '2026-12-02 01:00:00.000000'],
        'kitchens_approved_status_check',
    ],
]);

it('kitchens の CHECK は書き換えでも効く（DRAFT のまま公開にできない）', function (): void {
    $id = DB::table('kitchens')->insertGetId($this->kitchen);

    expect(fn () => DB::table('kitchens')->where('id', $id)->update(['published_at' => '2026-12-01 01:00:00.000000']))
        ->toThrow(QueryException::class, 'kitchens_published_status_check');
});

it('kitchen_signups の CHECK は期限が作った時刻より後の行だけを通す', function (string $expiresAt, bool $accepted): void {
    $insert = fn () => DB::table('kitchen_signups')->insert([...$this->signup, 'expires_at' => $expiresAt]);

    if ($accepted) {
        $insert();
        expect(DB::table('kitchen_signups')->count())->toBe(1);
    } else {
        expect($insert)->toThrow(QueryException::class, 'kitchen_signups_expires_check');
    }
})->with([
    '24 時間後' => ['2026-12-02 00:00:00.000000', true],
    '1 マイクロ秒後' => ['2026-12-01 00:00:00.000001', true],
    '同じ時刻' => ['2026-12-01 00:00:00.000000', false],
    '前' => ['2026-11-30 23:59:59.999999', false],
]);

it('1 店に有効なオーナーは 1 人だけで、soft delete した後は作れる', function (): void {
    $kitchenId = DB::table('kitchens')->insertGetId($this->kitchen);
    $firstId = DB::table('kitchen_accounts')->insertGetId([...$this->account, 'kitchen_id' => $kitchenId, 'email' => 'first@example.jp']);

    expect(fn () => DB::table('kitchen_accounts')->insert([...$this->account, 'kitchen_id' => $kitchenId, 'email' => 'second@example.jp']))
        ->toThrow(QueryException::class, 'kitchen_accounts_active_kitchen_key_unique');

    DB::table('kitchen_accounts')->where('id', $firstId)->update(['deleted_at' => '2026-12-02 00:00:00.000000']);
    DB::table('kitchen_accounts')->insert([...$this->account, 'kitchen_id' => $kitchenId, 'email' => 'second@example.jp']);

    expect(DB::table('kitchen_accounts')->where('kitchen_id', $kitchenId)->count())->toBe(2)
        ->and(DB::table('kitchen_accounts')->where('kitchen_id', $kitchenId)->whereNull('deleted_at')->value('email'))
        ->toBe('second@example.jp')
        ->and(DB::table('kitchen_accounts')->where('id', $firstId)->value('active_kitchen_key'))->toBeNull();
});

it('消していない行でメールは一意で、soft delete した後は同じメールで作れる', function (): void {
    $kitchenA = DB::table('kitchens')->insertGetId($this->kitchen);
    $kitchenB = DB::table('kitchens')->insertGetId($this->kitchen);
    $firstId = DB::table('kitchen_accounts')->insertGetId([...$this->account, 'kitchen_id' => $kitchenA, 'email' => 'same@example.jp']);

    expect(fn () => DB::table('kitchen_accounts')->insert([...$this->account, 'kitchen_id' => $kitchenB, 'email' => 'same@example.jp']))
        ->toThrow(QueryException::class, 'kitchen_accounts_active_email_key_unique');

    DB::table('kitchen_accounts')->where('id', $firstId)->update(['deleted_at' => '2026-12-02 00:00:00.000000']);
    DB::table('kitchen_accounts')->insert([...$this->account, 'kitchen_id' => $kitchenB, 'email' => 'same@example.jp']);

    expect(DB::table('kitchen_accounts')->where('email', 'same@example.jp')->count())->toBe(2)
        ->and(DB::table('kitchen_accounts')->where('id', $firstId)->value('active_email_key'))->toBeNull();
});

it('soft delete した行を戻すと、有効な行と重なるので断る', function (): void {
    $kitchenId = DB::table('kitchens')->insertGetId($this->kitchen);
    $firstId = DB::table('kitchen_accounts')->insertGetId([
        ...$this->account,
        'kitchen_id' => $kitchenId,
        'email' => 'first@example.jp',
        'deleted_at' => '2026-12-02 00:00:00.000000',
    ]);
    DB::table('kitchen_accounts')->insert([...$this->account, 'kitchen_id' => $kitchenId, 'email' => 'second@example.jp']);

    expect(fn () => DB::table('kitchen_accounts')->where('id', $firstId)->update(['deleted_at' => null]))
        ->toThrow(QueryException::class, 'kitchen_accounts_active_kitchen_key_unique');
});

it('kitchen_accounts は無い店を指せず、オーナーのいる店は消せない', function (): void {
    $missingKitchenId = (int) DB::table('kitchens')->max('id') + 1;

    expect(fn () => DB::table('kitchen_accounts')->insert([...$this->account, 'kitchen_id' => $missingKitchenId, 'email' => 'owner@example.jp']))
        ->toThrow(QueryException::class, 'kitchen_accounts_kitchen_id_foreign');

    $kitchenId = DB::table('kitchens')->insertGetId($this->kitchen);
    DB::table('kitchen_accounts')->insert([...$this->account, 'kitchen_id' => $kitchenId, 'email' => 'owner@example.jp']);

    expect(fn () => DB::table('kitchens')->where('id', $kitchenId)->delete())
        ->toThrow(QueryException::class, 'kitchen_accounts_kitchen_id_foreign');
});

it('token_hash は大文字と小文字を分けて比べ、同じ値は断る', function (): void {
    DB::table('kitchen_signups')->insert($this->signup);
    DB::table('kitchen_signups')->insert([...$this->signup, 'token_hash' => str_repeat('A', 64)]);

    expect(DB::table('kitchen_signups')->where('token_hash', str_repeat('a', 64))->count())->toBe(1)
        ->and(DB::table('kitchen_signups')->where('token_hash', str_repeat('A', 64))->count())->toBe(1);

    expect(fn () => DB::table('kitchen_signups')->insert($this->signup))
        ->toThrow(QueryException::class, 'kitchen_signups_token_hash_unique');
});

/*
| ここから下は DDL を流す。MySQL の DDL は RefreshDatabase のトランザクションを確定させるので、
| 各テストは表を元の形に戻して終える。
*/

it('6 本の migration は 2 回流しても落ちない', function (array $files): void {
    // kitchens を指す表は、先に外して最後に戻す（外すのは後の物から。menu_item_images と daily_menus は menu_items を指す）
    $dependents = array_map(SchemaAssertions::loadMigration(...), [
        '2026_12_06_000001_create_service_days_table.php',
        ...array_reverse(array_keys(SchemaAssertions::MENU_MIGRATIONS)),
        '2026_12_03_000002_create_site_qrs_table.php',
    ]);

    try {
        // 注文の表は service_days・menu_items・site_qrs を指すので、いちばん先に外して、いちばん後に戻す
        SchemaAssertions::dropOrderTables();

        foreach ($dependents as $dependent) {
            $dependent->down();
        }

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
        // 途中で落ちても、後のテストのために表を元の形に戻す（up は何度流しても落ちない）
        foreach (array_keys($files) as $file) {
            SchemaAssertions::loadMigration($file)->up();
        }
        foreach (array_reverse($dependents) as $dependent) {
            $dependent->up();
        }
        SchemaAssertions::restoreOrderTables();
    }
})->with('auth migrations');

it('migration は、途中で落ちて索引・外部キー・CHECK が無い表に、やり直しで足す', function (array $files): void {
    $before = array_map(SchemaAssertions::snapshot(...), $files);

    try {
        foreach (SchemaAssertions::checkConstraints('kitchens') as $check) {
            DB::statement('ALTER TABLE kitchens DROP CONSTRAINT '.$check);
        }
        DB::statement('ALTER TABLE kitchen_signups DROP CONSTRAINT kitchen_signups_expires_check');

        Schema::table('kitchens', function ($table): void {
            $table->dropIndex('kitchens_status_index');
        });
        Schema::table('kitchen_accounts', function ($table): void {
            $table->dropForeign('kitchen_accounts_kitchen_id_foreign');
            $table->dropIndex('kitchen_accounts_email_index');
            $table->dropUnique('kitchen_accounts_active_kitchen_key_unique');
            $table->dropUnique('kitchen_accounts_active_email_key_unique');
        });
        Schema::table('kitchen_signups', function ($table): void {
            $table->dropIndex('kitchen_signups_email_index');
            $table->dropUnique('kitchen_signups_token_hash_unique');
            $table->dropIndex('kitchen_signups_expires_at_index');
        });
        Schema::table('operators', function ($table): void {
            $table->dropUnique('operators_email_unique');
        });

        expect(SchemaAssertions::checkConstraints('kitchens'))->toBe([])
            ->and(Schema::getForeignKeys('kitchen_accounts'))->toBe([]);

        // kitchens の CHECK の一部は、後から列を足した migration が持つので、それも流し直す
        foreach ([...array_keys($files), SchemaAssertions::KITCHEN_PROFILE_COLUMNS_MIGRATION] as $file) {
            SchemaAssertions::loadMigration($file)->up();
        }

        expect(array_map(SchemaAssertions::snapshot(...), $files))->toBe($before);
    } finally {
        // 途中で落ちても、後のテストのために表を元の形に戻す（up は何度流しても落ちない）
        foreach ([...array_keys($files), SchemaAssertions::KITCHEN_PROFILE_COLUMNS_MIGRATION] as $file) {
            SchemaAssertions::loadMigration($file)->up();
        }
    }
})->with('auth migrations');
