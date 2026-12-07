<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Support\StateWrites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| 状態の列の守り（設計書 §11-2 の 7）の抜け道を塞いだかを確かめる。
| 1. insert の仲間（saveQuietly の保存もここを通る）
| 2. 物理削除と soft delete
| 3. 断った後、手元のモデルに書きかけの値を残さない
| 4. factory は状態の列を指定して作れる
*/

// 表の全部の行を、cast を通さずに DB から読む
$rows = fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

describe('insert の仲間', function () use ($rows): void {
    it('run の外で、:dataset に状態の列を渡すと断り、行は増えない', function (string $table, string $method, Closure $write) use ($rows): void {
        $owner = KitchenAccount::factory()->create();
        Operator::factory()->create();
        $before = $rows($table);

        expect(fn () => $write($owner))->toThrow(LogicException::class, "決まった所の外で {$method} できません。");
        expect($rows($table))->toBe($before);
    })->with([
        'insert の行の配列（2 行目にだけ状態の列）' => ['kitchens', 'insert', fn () => Kitchen::query()->insert([
            ['notify_email' => 'a@example.jp'],
            ['notify_email' => 'b@example.jp', 'image_quota' => 100],
        ])],
        'insertUsing' => ['kitchens', 'insertUsing', fn () => Kitchen::query()->insertUsing(['notify_email', 'status'], DB::query()->selectRaw("'a@example.jp', 'APPROVED'"))],
        'オーナーの kitchen_id' => ['kitchen_accounts', 'insert', fn (KitchenAccount $o) => KitchenAccount::query()->insert(['kitchen_id' => $o->kitchen_id, 'email' => 'x@example.jp'])],
    ]);

    it('run の外で、:dataset で状態の列を持つ店を作ると断る', function (Closure $save): void {
        // status（DRAFT）は状態の列。saving を通らない保存でも、insert で止まる
        $kitchen = Kitchen::factory()->make();

        expect(fn () => $save($kitchen))->toThrow(LogicException::class, '状態の列を持つ Kitchen は、決まった所の外で insertGetId できません。');
        expect(DB::table('kitchens')->count())->toBe(0);
    })->with([
        'saveQuietly' => fn (Kitchen $k) => $k->saveQuietly(),
    ]);
});

describe('物理削除と soft delete', function () use ($rows): void {
    it('run の外で、:dataset は断り、行は残る', function (string $table, Closure $make, Closure $delete) use ($rows): void {
        $model = $make();
        $before = $rows($table);

        expect(fn () => $delete($model))->toThrow(LogicException::class, '決まった所の外で');
        expect($rows($table))->toBe($before);
    })->with([
        '運営者の delete' => ['operators', fn () => Operator::factory()->create(), fn (Operator $m) => $m->delete()],
        '店の forceDelete' => ['kitchens', fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->forceDelete()],
        'オーナーのクエリビルダーの forceDelete' => ['kitchen_accounts', fn () => KitchenAccount::factory()->create(), fn (KitchenAccount $m) => KitchenAccount::query()->whereKey($m->id)->forceDelete()],
    ]);

    it('run の外で forceDelete を断った後、run の中の delete は soft delete のまま', function (Closure $force): void {
        $kitchen = Kitchen::factory()->create();

        expect(fn () => $force($kitchen))->toThrow(LogicException::class);

        StateWrites::run(fn () => $kitchen->delete());

        expect(DB::table('kitchens')->where('id', $kitchen->id)->value('deleted_at'))->not->toBeNull();
    })->with([
        'forceDelete' => fn (Kitchen $k) => $k->forceDelete(),
    ]);
});

describe('断った後の手元のモデル', function (): void {
    it('run の外で :dataset を断った後、モデルに書きかけの値が残らない', function (Closure $make, Closure $write): void {
        $model = $make();
        $attributes = $model->getAttributes();

        expect(fn () => $write($model))->toThrow(LogicException::class, '決まった所の外で');

        expect($model->isDirty())->toBeFalse()
            ->and($model->getAttributes())->toBe($attributes)
            ->and($model->exists)->toBeTrue();
    })->with([
        '店の delete' => [fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->delete()],
        '店の increment' => [fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->increment('image_quota')],
    ]);
});

describe('factory', function (): void {
    it(':dataset の factory は、run の外でも状態の列を指定して作れ、作った後は印が残らない', function (Closure $create, string $table, string $column, mixed $expected): void {
        $model = $create();

        expect(DB::table($table)->where('id', $model->getKey())->value($column))->toBe($expected)
            ->and(StateWrites::active())->toBeFalse();
    })->with([
        'Kitchen' => [fn () => Kitchen::factory()->create(['image_quota' => 7]), 'kitchens', 'image_quota', 7],
    ]);
});
