<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

/*
| 注文と明細の表（設計書 §10-3・§5-3・§12-1・D-28）。DB が守る大事な約束だけを確かめる。
| 店 A の QR から店 B のお弁当の日に入れない（複合 FK・P-6）・受取番号と決済の ID の一意・状態と受取番号の CHECK・お金の記録を守る外部キー。
*/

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
        'trade_name' => 'ひるたす',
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

    // PENDING の注文（status は既定に任せる）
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

it('orders の CHECK は、状態と受取番号の合わない組を断る', function (array $values, string $check): void {
    expect(fn () => DB::table('orders')->insert([...$this->order, ...$values]))
        ->toThrow(QueryException::class, $check);

    expect(DB::table('orders')->count())->toBe(0);
})->with([
    '受取番号の無い PAID' => [['status' => 'PAID', 'receipt_no' => null], 'orders_paid_receipt_no_check'],
    '受取番号のある PENDING' => [['status' => 'PENDING', 'receipt_no' => 1], 'orders_receipt_no_status_check'],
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

it('order_lines の CHECK は外の値を断る', function (array $values, string $check): void {
    $orderId = DB::table('orders')->insertGetId($this->order);

    expect(fn () => DB::table('order_lines')->insert([...$this->line, 'order_id' => $orderId, ...$values]))
        ->toThrow(QueryException::class, $check);

    expect(DB::table('order_lines')->count())->toBe(0);
})->with([
    '数 0' => [['quantity' => 0], 'order_lines_quantity_check'],
    '売値が店の価格より安い' => [['unit_price' => 600, 'sale_price' => 599], 'order_lines_sale_price_check'],
]);
