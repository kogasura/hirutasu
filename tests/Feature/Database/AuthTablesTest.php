<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

/*
| 店とログインの表（設計書 §10-3）。店の状態と時刻の食い違いを断る CHECK（代表）と、ログインに使う一意を確かめる。
*/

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

it('kitchens の CHECK は状態と時刻の食い違いを断る', function (array $row, string $check): void {
    expect(fn () => DB::table('kitchens')->insert([...$this->kitchen, ...$row]))
        ->toThrow(QueryException::class, $check);
})->with([
    'DRAFT のまま published_at' => [['published_at' => '2026-12-01 01:00:00.000000'], 'kitchens_published_status_check'],
    'SUSPENDED なのに suspended_at が無い' => [['status' => 'SUSPENDED', 'approved_via' => 'AUTO'], 'kitchens_suspended_check'],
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

it('token_hash は大文字と小文字を分けて比べ、同じ値は断る', function (): void {
    DB::table('kitchen_signups')->insert($this->signup);
    DB::table('kitchen_signups')->insert([...$this->signup, 'token_hash' => str_repeat('A', 64)]);

    expect(DB::table('kitchen_signups')->where('token_hash', str_repeat('a', 64))->count())->toBe(1)
        ->and(DB::table('kitchen_signups')->where('token_hash', str_repeat('A', 64))->count())->toBe(1);

    expect(fn () => DB::table('kitchen_signups')->insert($this->signup))
        ->toThrow(QueryException::class, 'kitchen_signups_token_hash_unique');
});
