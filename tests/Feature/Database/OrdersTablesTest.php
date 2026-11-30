<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

/*
| 注文と明細の表（設計書 §10-3・§5-3・§12-1・D-28）。列・索引・外部キー・CHECK・一意と、やり直しで落ちない形を確かめる。
| 店 A の QR から店 B のお弁当の日に入れないこと（複合 FK・P-6）もここで見る。
*/

dataset('order migrations', [
    '2 本' => [SchemaAssertions::ORDER_MIGRATIONS],
]);

beforeEach(function (): void {
    $this->kitchenA = DB::table('kitchens')->insertGetId(SchemaAssertions::KITCHEN_PREVIOUS_ROW);
    $this->kitchenB = DB::table('kitchens')->insertGetId(SchemaAssertions::KITCHEN_PREVIOUS_ROW);

    $this->site = DB::table('sites')->insertGetId([
        'name' => '丸の内の現場',
        'prefecture' => 13,
        'address' => '千代田区丸の内 1-1-1',
        'created_at' => '2026-12-03 00:00:00.000000',
        'updated_at' => '2026-12-03 00:00:00.000000',
    ]);

    // 同じ現場の QR は店 A の分だけ。店 B の QR は無い
    DB::table('site_qrs')->insert([
        'site_id' => $this->site,
        'kitchen_id' => $this->kitchenA,
        'token_hash' => str_repeat('a', 64),
        'issued_at' => '2026-12-03 00:00:00.000000',
        'created_at' => '2026-12-03 00:00:00.000000',
        'updated_at' => '2026-12-03 00:00:00.000000',
    ]);

    $this->seller = DB::table('sellers')->insertGetId([
        'trade_name' => '昼タス',
        'address_mode' => 'ON_REQUEST',
        'email' => 'ops@example.jp',
        'valid_from' => '2026-12-03 00:00:00.000000',
        'created_at' => '2026-12-03 00:00:00.000000',
    ]);

    // 2026-12-10 のお弁当の日（店 A・店 B）と、2026-12-11 の店 A の日。締切は前日 12:00 JST（= 03:00 UTC）
    $day = fn (int $kitchenId, string $date, string $cutoff): int => DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchenId,
        'service_date' => $date,
        'cutoff_at' => $cutoff,
        'created_at' => '2026-12-06 00:00:00.000000',
        'updated_at' => '2026-12-06 00:00:00.000000',
    ]);
    $this->dayA = $day($this->kitchenA, '2026-12-10', '2026-12-09 03:00:00.000000');
    $this->dayB = $day($this->kitchenB, '2026-12-10', '2026-12-09 03:00:00.000000');
    $this->dayA2 = $day($this->kitchenA, '2026-12-11', '2026-12-10 03:00:00.000000');

    $this->menuItem = DB::table('menu_items')->insertGetId([
        'kitchen_id' => $this->kitchenA,
        'name' => '日替わり弁当',
        'unit_price' => 600,
        'created_at' => '2026-12-04 00:00:00.000000',
        'updated_at' => '2026-12-04 00:00:00.000000',
    ]);

    // 前の版のコードが書く列だけの PENDING の注文（status は既定に任せる）
    $this->order = [
        'service_day_id' => $this->dayA,
        'site_id' => $this->site,
        'kitchen_id' => $this->kitchenA,
        'hold_expires_at' => '2026-12-08 01:10:00.000000',
        'livemode' => false,
        'amount' => 1300,
        'site_name_snapshot' => '丸の内の現場',
        'site_prefecture_snapshot' => 13,
        'site_address_snapshot' => '千代田区丸の内 1-1-1',
        'seller_id' => $this->seller,
        'stripe_account_id' => 'acct_1TestAccount',
        'notice_consent_version' => '2026-12-01',
        'created_at' => '2026-12-08 01:00:00.000000',
        'updated_at' => '2026-12-08 01:00:00.000000',
    ];

    $this->line = [
        'menu_item_id' => $this->menuItem,
        'name' => '日替わり弁当',
        'unit_price' => 600,
        'sale_price' => 650,
        'tax_category' => 'REDUCED',
        'tax_rate' => 8,
        'quantity' => 2,
        'created_at' => '2026-12-08 01:00:00.000000',
    ];
});

it('orders の列・索引・外部キー・CHECK は決めた形で、照合は決めた列だけ bin', function (): void {
    expect(SchemaAssertions::columnTypes('orders'))->toBe([
        'id' => 'bigint unsigned not null',
        'service_day_id' => 'bigint unsigned not null',
        'site_id' => 'bigint unsigned not null',
        'kitchen_id' => 'bigint unsigned not null',
        'status' => 'varchar(20) not null',
        'hold_expires_at' => 'datetime(6) not null',
        'checkout_session_id' => 'varchar(255) null',
        'livemode' => 'tinyint(1) not null',
        'payment_intent_id' => 'varchar(255) null',
        'access_token_hash' => 'char(64) null',
        'receipt_no' => 'int null',
        'amount' => 'int not null',
        'refund_status' => 'varchar(20) null',
        'refund_id' => 'varchar(255) null',
        'site_name_snapshot' => 'varchar(100) not null',
        'site_prefecture_snapshot' => 'tinyint unsigned not null',
        'site_address_snapshot' => 'varchar(255) not null',
        'seller_id' => 'bigint unsigned not null',
        'stripe_account_id' => 'varchar(255) not null',
        'paid_at' => 'datetime(6) null',
        'notice_consent_version' => 'varchar(20) not null',
        'created_at' => 'datetime(6) not null',
        'updated_at' => 'datetime(6) not null',
    ]);

    foreach (['status', 'refund_status'] as $column) {
        expect(SchemaAssertions::collation('orders', $column))->toBe('utf8mb4_0900_bin');
    }
    foreach (['checkout_session_id', 'payment_intent_id', 'access_token_hash', 'refund_id', 'stripe_account_id'] as $column) {
        expect(SchemaAssertions::collation('orders', $column))->toBe('ascii_bin');
    }

    // 複合 FK は (service_day_id, kitchen_id, status) と (site_id, kitchen_id) の索引を使う。seller_id は自分の索引。
    // (status, hold_expires_at) は片付け（S-2）の索引
    expect(SchemaAssertions::indexes('orders'))->toBe([
        'orders_access_token_hash_unique' => [['access_token_hash'], true],
        'orders_checkout_session_id_unique' => [['checkout_session_id'], true],
        'orders_payment_intent_id_unique' => [['payment_intent_id'], true],
        'orders_refund_id_unique' => [['refund_id'], true],
        'orders_seller_id_index' => [['seller_id'], false],
        'orders_service_day_id_kitchen_id_status_index' => [['service_day_id', 'kitchen_id', 'status'], false],
        'orders_service_day_id_receipt_no_unique' => [['service_day_id', 'receipt_no'], true],
        'orders_site_id_kitchen_id_index' => [['site_id', 'kitchen_id'], false],
        'orders_status_hold_expires_at_index' => [['status', 'hold_expires_at'], false],
        'primary' => [['id'], true],
    ]);

    expect(SchemaAssertions::foreignKeys('orders'))->toBe([
        ['orders_seller_id_foreign', ['seller_id'], 'sellers', ['id'], 'restrict', 'restrict'],
        ['orders_service_day_id_kitchen_id_foreign', ['service_day_id', 'kitchen_id'], 'service_days', ['id', 'kitchen_id'], 'restrict', 'restrict'],
        ['orders_site_id_kitchen_id_foreign', ['site_id', 'kitchen_id'], 'site_qrs', ['site_id', 'kitchen_id'], 'restrict', 'restrict'],
    ]);

    expect(SchemaAssertions::checkConstraints('orders'))->toBe([
        'orders_amount_check',
        'orders_paid_receipt_no_check',
        'orders_receipt_no_check',
        'orders_receipt_no_status_check',
        'orders_refund_status_check',
        'orders_site_prefecture_snapshot_check',
        'orders_status_check',
    ]);

    // 状態の既定は PENDING。受取番号・決済の ID・返金・支払いの時刻は NULL。期限はマイクロ秒まで残す
    $id = DB::table('orders')->insertGetId([...$this->order, 'hold_expires_at' => '2026-12-08 01:10:00.123456']);
    expect((array) DB::table('orders')->where('id', $id)->first([
        'status', 'hold_expires_at', 'receipt_no', 'checkout_session_id', 'payment_intent_id', 'refund_status', 'refund_id', 'paid_at', 'access_token_hash',
    ]))->toBe([
        'status' => 'PENDING',
        'hold_expires_at' => '2026-12-08 01:10:00.123456',
        'receipt_no' => null,
        'checkout_session_id' => null,
        'payment_intent_id' => null,
        'refund_status' => null,
        'refund_id' => null,
        'paid_at' => null,
        'access_token_hash' => null,
    ]);
});

it('order_lines の列・索引・外部キー・CHECK は決めた形で、tax_category は utf8mb4_0900_bin', function (): void {
    expect(SchemaAssertions::columnTypes('order_lines'))->toBe([
        'id' => 'bigint unsigned not null',
        'order_id' => 'bigint unsigned not null',
        'menu_item_id' => 'bigint unsigned not null',
        'name' => 'varchar(100) not null',
        'unit_price' => 'int not null',
        'sale_price' => 'int not null',
        'tax_category' => 'varchar(20) not null',
        'tax_rate' => 'tinyint unsigned not null',
        'quantity' => 'int not null',
        'created_at' => 'datetime(6) not null',
    ]);

    expect(SchemaAssertions::collation('order_lines', 'tax_category'))->toBe('utf8mb4_0900_bin');

    expect(SchemaAssertions::indexes('order_lines'))->toBe([
        'order_lines_menu_item_id_index' => [['menu_item_id'], false],
        'order_lines_order_id_index' => [['order_id'], false],
        'primary' => [['id'], true],
    ]);

    expect(SchemaAssertions::foreignKeys('order_lines'))->toBe([
        ['order_lines_menu_item_id_foreign', ['menu_item_id'], 'menu_items', ['id'], 'restrict', 'restrict'],
        ['order_lines_order_id_foreign', ['order_id'], 'orders', ['id'], 'cascade', 'restrict'],
    ]);

    expect(SchemaAssertions::checkConstraints('order_lines'))->toBe([
        'order_lines_quantity_check',
        'order_lines_sale_price_check',
        'order_lines_tax_category_check',
        'order_lines_tax_rate_check',
        'order_lines_unit_price_check',
    ]);
});

it('orders の CHECK は決めた組を通す', function (array $values): void {
    $id = DB::table('orders')->insertGetId([...$this->order, ...$values]);

    expect((array) DB::table('orders')->where('id', $id)->first(array_keys($values)))->toBe($values);
})->with([
    'PENDING' => [['status' => 'PENDING', 'receipt_no' => null]],
    'PAID と受取番号' => [['status' => 'PAID', 'receipt_no' => 1]],
    'PAID から取り消した CANCELED と受取番号' => [['status' => 'CANCELED', 'receipt_no' => 3, 'refund_status' => 'PENDING']],
    '払う前の CANCELED' => [['status' => 'CANCELED', 'receipt_no' => null]],
    'EXPIRED' => [['status' => 'EXPIRED', 'receipt_no' => null]],
    '返金の SUCCEEDED' => [['status' => 'CANCELED', 'receipt_no' => 1, 'refund_status' => 'SUCCEEDED']],
    '返金の FAILED' => [['status' => 'CANCELED', 'receipt_no' => 1, 'refund_status' => 'FAILED']],
    '金額 0' => [['amount' => 0]],
    '都道府県の控えの端 1' => [['site_prefecture_snapshot' => 1]],
    '都道府県の控えの端 47' => [['site_prefecture_snapshot' => 47]],
]);

it('orders の CHECK は外の値と、状態と受取番号の合わない組を断る', function (array $values, string $check): void {
    expect(fn () => DB::table('orders')->insert([...$this->order, ...$values]))
        ->toThrow(QueryException::class, $check);

    expect(DB::table('orders')->count())->toBe(0);
})->with([
    'status の外の値' => [['status' => 'REFUNDED'], 'orders_status_check'],
    'status が空' => [['status' => ''], 'orders_status_check'],
    'status が小文字' => [['status' => 'pending'], 'orders_status_check'],
    'status の後ろに空白' => [['status' => 'PENDING '], 'orders_status_check'],
    'refund_status の外の値' => [['refund_status' => 'CANCELED'], 'orders_refund_status_check'],
    'refund_status が小文字' => [['refund_status' => 'pending'], 'orders_refund_status_check'],
    '金額が負' => [['amount' => -1], 'orders_amount_check'],
    '受取番号 0' => [['status' => 'PAID', 'receipt_no' => 0], 'orders_receipt_no_check'],
    '受取番号の無い PAID' => [['status' => 'PAID', 'receipt_no' => null], 'orders_paid_receipt_no_check'],
    '受取番号のある PENDING' => [['status' => 'PENDING', 'receipt_no' => 1], 'orders_receipt_no_status_check'],
    '受取番号のある EXPIRED' => [['status' => 'EXPIRED', 'receipt_no' => 1], 'orders_receipt_no_status_check'],
    '都道府県の控え 0' => [['site_prefecture_snapshot' => 0], 'orders_site_prefecture_snapshot_check'],
    '都道府県の控え 48' => [['site_prefecture_snapshot' => 48], 'orders_site_prefecture_snapshot_check'],
]);

it('orders の CHECK は書き換えでも効く', function (): void {
    $id = DB::table('orders')->insertGetId([...$this->order, 'status' => 'PAID', 'receipt_no' => 1]);

    expect(fn () => DB::table('orders')->where('id', $id)->update(['receipt_no' => null]))
        ->toThrow(QueryException::class, 'orders_paid_receipt_no_check');
    expect(fn () => DB::table('orders')->where('id', $id)->update(['status' => 'EXPIRED']))
        ->toThrow(QueryException::class, 'orders_receipt_no_status_check');

    expect((array) DB::table('orders')->where('id', $id)->first(['status', 'receipt_no']))
        ->toBe(['status' => 'PAID', 'receipt_no' => 1]);
});

it('片付け（S-2）の 2 つの引き方は、status で始まる索引を候補に持つ（表を全部読まない）', function (string $sql, array $bindings): void {
    $plan = (array) DB::selectOne('EXPLAIN '.$sql, $bindings);

    expect(explode(',', (string) $plan['possible_keys']))->toContain('orders_status_hold_expires_at_index');
})->with([
    '期限切れの PENDING' => [
        "SELECT id FROM orders WHERE status = 'PENDING' AND hold_expires_at < ? ORDER BY hold_expires_at LIMIT 50",
        ['2026-12-08 01:10:00.000000'],
    ],
    '返金の拾い直し' => [
        "SELECT id FROM orders WHERE status = 'CANCELED' AND refund_status = 'PENDING' AND refund_id IS NULL AND updated_at < ? LIMIT 50",
        ['2026-12-08 01:10:00.000000'],
    ],
]);

it('受取番号はお弁当の日の中で 1 つで、別の日なら同じ番号を振れ、NULL は重なってよい', function (): void {
    DB::table('orders')->insert([...$this->order, 'status' => 'PAID', 'receipt_no' => 1]);
    DB::table('orders')->insert([...$this->order, 'service_day_id' => $this->dayA2, 'status' => 'PAID', 'receipt_no' => 1]);
    DB::table('orders')->insert($this->order);
    DB::table('orders')->insert($this->order);

    expect(fn () => DB::table('orders')->insert([...$this->order, 'status' => 'CANCELED', 'receipt_no' => 1]))
        ->toThrow(QueryException::class, 'orders_service_day_id_receipt_no_unique');

    expect(DB::table('orders')->count())->toBe(4);
});

it('決済の ID と完了画面のトークンのハッシュは一意で、大文字と小文字を分け、NULL は重なってよい', function (string $column, string $value): void {
    DB::table('orders')->insert([...$this->order, $column => $value]);
    // 大文字にした値は別の値
    DB::table('orders')->insert([...$this->order, $column => strtoupper($value)]);
    DB::table('orders')->insert($this->order);
    DB::table('orders')->insert($this->order);

    expect(DB::table('orders')->where($column, $value)->count())->toBe(1);

    expect(fn () => DB::table('orders')->insert([...$this->order, $column => $value]))
        ->toThrow(QueryException::class, "orders_{$column}_unique");

    expect(DB::table('orders')->count())->toBe(4);
})->with([
    'checkout_session_id' => ['checkout_session_id', 'cs_test_a1b2c3'],
    'payment_intent_id' => ['payment_intent_id', 'pi_test_a1b2c3'],
    'refund_id' => ['refund_id', 're_test_a1b2c3'],
    'access_token_hash' => ['access_token_hash', str_repeat('ab', 32)],
]);

it('店 A の QR から店 B のお弁当の日に入れない（複合 FK）', function (): void {
    // 店 A の QR のまま、店 B の日を指す
    expect(fn () => DB::table('orders')->insert([...$this->order, 'service_day_id' => $this->dayB]))
        ->toThrow(QueryException::class, 'orders_service_day_id_kitchen_id_foreign');

    // 店 B の日に店 B として入れるには、その現場の店 B の QR が要る（無い）
    expect(fn () => DB::table('orders')->insert([...$this->order, 'service_day_id' => $this->dayB, 'kitchen_id' => $this->kitchenB]))
        ->toThrow(QueryException::class, 'orders_site_id_kitchen_id_foreign');

    expect(DB::table('orders')->count())->toBe(0);

    // 店 B の QR を作れば、店 B の日に入れられる
    DB::table('site_qrs')->insert([
        'site_id' => $this->site,
        'kitchen_id' => $this->kitchenB,
        'token_hash' => str_repeat('b', 64),
        'created_at' => '2026-12-03 00:00:00.000000',
        'updated_at' => '2026-12-03 00:00:00.000000',
    ]);
    DB::table('orders')->insert([...$this->order, 'service_day_id' => $this->dayB, 'kitchen_id' => $this->kitchenB]);

    expect(DB::table('orders')->count())->toBe(1);
});

it('orders は無い売り手を指せず、注文のある日・QR・売り手の版は消せず、付け替えられない', function (): void {
    $missingSellerId = (int) DB::table('sellers')->max('id') + 1;

    expect(fn () => DB::table('orders')->insert([...$this->order, 'seller_id' => $missingSellerId]))
        ->toThrow(QueryException::class, 'orders_seller_id_foreign');

    DB::table('orders')->insert($this->order);

    expect(fn () => DB::table('service_days')->where('id', $this->dayA)->delete())
        ->toThrow(QueryException::class, 'orders_service_day_id_kitchen_id_foreign');
    expect(fn () => DB::table('site_qrs')->where('site_id', $this->site)->delete())
        ->toThrow(QueryException::class, 'orders_site_id_kitchen_id_foreign');
    expect(fn () => DB::table('site_qrs')->where('site_id', $this->site)->update(['kitchen_id' => $this->kitchenB]))
        ->toThrow(QueryException::class, 'orders_site_id_kitchen_id_foreign');
    // 売り手の表は Eloquent では消せない（SellerBuilder）。素の SQL でも外部キーが断る
    expect(fn () => DB::table('sellers')->where('id', $this->seller)->delete())
        ->toThrow(QueryException::class, 'orders_seller_id_foreign');
});

it('order_lines の CHECK は決めた値を通す', function (array $values): void {
    $orderId = DB::table('orders')->insertGetId($this->order);
    $id = DB::table('order_lines')->insertGetId([...$this->line, 'order_id' => $orderId, ...$values]);

    expect((array) DB::table('order_lines')->where('id', $id)->first(array_keys($values)))->toBe($values);
})->with([
    '軽減 8%' => [['tax_category' => 'REDUCED', 'tax_rate' => 8]],
    '標準 10%' => [['tax_category' => 'STANDARD', 'tax_rate' => 10]],
    '率 1%' => [['tax_rate' => 1]],
    '売値＝店の価格（加算額 0）' => [['unit_price' => 600, 'sale_price' => 600]],
    '店の価格 0' => [['unit_price' => 0, 'sale_price' => 0]],
    '数 1' => [['quantity' => 1]],
]);

it('order_lines の CHECK は外の値を断る', function (array $values, string $check): void {
    $orderId = DB::table('orders')->insertGetId($this->order);

    expect(fn () => DB::table('order_lines')->insert([...$this->line, 'order_id' => $orderId, ...$values]))
        ->toThrow(QueryException::class, $check);

    expect(DB::table('order_lines')->count())->toBe(0);
})->with([
    '数 0' => [['quantity' => 0], 'order_lines_quantity_check'],
    '数が負' => [['quantity' => -1], 'order_lines_quantity_check'],
    '店の価格が負' => [['unit_price' => -1, 'sale_price' => 0], 'order_lines_unit_price_check'],
    '売値が店の価格より安い' => [['unit_price' => 600, 'sale_price' => 599], 'order_lines_sale_price_check'],
    '率 5%' => [['tax_rate' => 5], 'order_lines_tax_rate_check'],
    '率 0%' => [['tax_rate' => 0], 'order_lines_tax_rate_check'],
    '区分の外の値' => [['tax_category' => 'EXEMPT'], 'order_lines_tax_category_check'],
    '区分が小文字' => [['tax_category' => 'reduced'], 'order_lines_tax_category_check'],
    '区分の後ろに空白' => [['tax_category' => 'REDUCED '], 'order_lines_tax_category_check'],
]);

it('order_lines は無い注文と品目を指せず、明細のある品目は消せず、注文を消すと明細も消える', function (): void {
    $missingOrderId = (int) DB::table('orders')->max('id') + 1;
    $missingMenuItemId = (int) DB::table('menu_items')->max('id') + 1;

    expect(fn () => DB::table('order_lines')->insert([...$this->line, 'order_id' => $missingOrderId]))
        ->toThrow(QueryException::class, 'order_lines_order_id_foreign');

    $orderId = DB::table('orders')->insertGetId($this->order);
    $otherOrderId = DB::table('orders')->insertGetId($this->order);

    expect(fn () => DB::table('order_lines')->insert([...$this->line, 'order_id' => $orderId, 'menu_item_id' => $missingMenuItemId]))
        ->toThrow(QueryException::class, 'order_lines_menu_item_id_foreign');

    DB::table('order_lines')->insert([...$this->line, 'order_id' => $orderId]);
    DB::table('order_lines')->insert([...$this->line, 'order_id' => $orderId, 'quantity' => 1]);
    DB::table('order_lines')->insert([...$this->line, 'order_id' => $otherOrderId]);

    expect(fn () => DB::table('menu_items')->where('id', $this->menuItem)->delete())
        ->toThrow(QueryException::class, 'order_lines_menu_item_id_foreign');

    DB::table('orders')->where('id', $orderId)->delete();

    expect(DB::table('order_lines')->where('order_id', $orderId)->count())->toBe(0)
        ->and(DB::table('order_lines')->where('order_id', $otherOrderId)->count())->toBe(1);
});

/*
| ここから下は DDL を流す。DDL がトランザクションを確定させると、RefreshDatabase は次のテストの前に migrate:fresh を流し直す。
| finally の up は、同じテストの中で後の検査を続けるための物。
*/

it('2 本の migration は 2 回流しても落ちない', function (array $files): void {
    try {
        SchemaAssertions::dropOrderTables();

        foreach ($files as $table) {
            expect(Schema::hasTable($table))->toBeFalse();
        }

        SchemaAssertions::restoreOrderTables();
        $before = array_map(SchemaAssertions::snapshot(...), $files);

        SchemaAssertions::restoreOrderTables();

        expect(array_map(SchemaAssertions::snapshot(...), $files))->toBe($before);
    } finally {
        SchemaAssertions::restoreOrderTables();
    }
})->with('order migrations');

it('migration は、途中で落ちて索引・外部キー・CHECK が無い表に、やり直しで足す', function (array $files): void {
    $before = array_map(SchemaAssertions::snapshot(...), $files);

    try {
        foreach ($files as $table) {
            foreach (SchemaAssertions::checkConstraints($table) as $check) {
                DB::statement('ALTER TABLE '.$table.' DROP CONSTRAINT '.$check);
            }
        }

        // 外部キーが使う索引は、外部キーを先に外す
        Schema::table('order_lines', function ($table): void {
            $table->dropForeign('order_lines_order_id_foreign');
            $table->dropForeign('order_lines_menu_item_id_foreign');
        });
        Schema::table('order_lines', function ($table): void {
            $table->dropIndex('order_lines_order_id_index');
            $table->dropIndex('order_lines_menu_item_id_index');
        });
        Schema::table('orders', function ($table): void {
            $table->dropForeign('orders_service_day_id_kitchen_id_foreign');
            $table->dropForeign('orders_site_id_kitchen_id_foreign');
            $table->dropForeign('orders_seller_id_foreign');
        });
        Schema::table('orders', function ($table): void {
            $table->dropIndex('orders_service_day_id_kitchen_id_status_index');
            $table->dropIndex('orders_site_id_kitchen_id_index');
            $table->dropIndex('orders_seller_id_index');
            $table->dropIndex('orders_status_hold_expires_at_index');
            $table->dropUnique('orders_service_day_id_receipt_no_unique');
            $table->dropUnique('orders_checkout_session_id_unique');
            $table->dropUnique('orders_payment_intent_id_unique');
            $table->dropUnique('orders_refund_id_unique');
            $table->dropUnique('orders_access_token_hash_unique');
        });

        foreach ($files as $table) {
            expect(SchemaAssertions::indexes($table))->toBe(['primary' => [['id'], true]])
                ->and(Schema::getForeignKeys($table))->toBe([])
                ->and(SchemaAssertions::checkConstraints($table))->toBe([]);
        }

        SchemaAssertions::restoreOrderTables();

        expect(array_map(SchemaAssertions::snapshot(...), $files))->toBe($before);
    } finally {
        SchemaAssertions::restoreOrderTables();
    }
})->with('order migrations');
