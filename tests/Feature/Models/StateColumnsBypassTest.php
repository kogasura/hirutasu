<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| 状態の列の守り（設計書 §11-2 の 7）の抜け道を塞いだかを確かめる。
| 1. insert の仲間（saveQuietly・withoutEvents の保存もここを通る）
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
        'insert の 1 行' => ['kitchens', 'insert', fn () => Kitchen::query()->insert(['notify_email' => 'a@example.jp', 'status' => 'APPROVED'])],
        'insert の行の配列（2 行目にだけ状態の列）' => ['kitchens', 'insert', fn () => Kitchen::query()->insert([
            ['notify_email' => 'a@example.jp'],
            ['notify_email' => 'b@example.jp', 'image_quota' => 100],
        ])],
        'insert の表の名前つきの列' => ['kitchens', 'insert', fn () => Kitchen::query()->insert(['notify_email' => 'a@example.jp', 'kitchens.status' => 'APPROVED'])],
        'insert の名前つきの引数' => ['kitchens', 'insert', fn () => Kitchen::query()->insert(values: ['notify_email' => 'a@example.jp', 'status' => 'APPROVED'])],
        'insertGetId' => ['kitchens', 'insertGetId', fn () => Kitchen::query()->insertGetId(['notify_email' => 'a@example.jp', 'published_at' => '2026-12-01 00:00:00'])],
        'insertOrIgnore' => ['kitchens', 'insertOrIgnore', fn () => Kitchen::query()->insertOrIgnore([['notify_email' => 'a@example.jp', 'deleted_at' => '2026-12-01 00:00:00']])],
        'insertOrIgnoreReturning' => ['kitchens', 'insertOrIgnoreReturning', fn () => Kitchen::query()->insertOrIgnoreReturning(['notify_email' => 'a@example.jp', 'status' => 'APPROVED'])],
        'insertUsing' => ['kitchens', 'insertUsing', fn () => Kitchen::query()->insertUsing(['notify_email', 'status'], DB::query()->selectRaw("'a@example.jp', 'APPROVED'"))],
        'insertUsing の列が空（全部の列に書く）' => ['kitchens', 'insertUsing', fn () => Kitchen::query()->insertUsing([], DB::table('kitchens')->select('*'))],
        'insertOrIgnoreUsing' => ['kitchens', 'insertOrIgnoreUsing', fn () => Kitchen::query()->insertOrIgnoreUsing(['notify_email', 'image_quota'], DB::query()->selectRaw("'a@example.jp', 100"))],
        'オーナーの kitchen_id' => ['kitchen_accounts', 'insert', fn (KitchenAccount $o) => KitchenAccount::query()->insert(['kitchen_id' => $o->kitchen_id, 'email' => 'x@example.jp'])],
        '運営者の disabled_at' => ['operators', 'insertGetId', fn () => Operator::query()->insertGetId(['email' => 'x@example.jp', 'disabled_at' => '2026-12-01 00:00:00'])],
    ]);

    it('run の外で、saveQuietly・withoutEvents で状態の列を持つ店を作ると断る', function (Closure $save): void {
        // status（DRAFT）は状態の列。saving を通らない保存でも、insert で止まる
        $kitchen = Kitchen::factory()->make();

        expect(fn () => $save($kitchen))->toThrow(LogicException::class, '状態の列を持つ Kitchen は、決まった所の外で insertGetId できません。');
        expect(DB::table('kitchens')->count())->toBe(0);
    })->with([
        'saveQuietly' => fn (Kitchen $k) => $k->saveQuietly(),
        'withoutEvents' => fn (Kitchen $k) => Model::withoutEvents(fn () => $k->save()),
    ]);

    it('run の外でも、守らない列だけなら insert できる', function (): void {
        $at = ['created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'];

        Kitchen::query()->insert(['name' => '一', 'notify_email' => 'a@example.jp', ...$at]);
        Kitchen::query()->insert([['name' => '二', 'notify_email' => 'b@example.jp', ...$at], ['name' => '三', 'notify_email' => 'c@example.jp', ...$at]]);
        Kitchen::query()->insertUsing(['name', 'notify_email', 'created_at', 'updated_at'], DB::query()->selectRaw("'四', 'd@example.jp', '2026-12-01', '2026-12-01'"));
        $id = Operator::query()->insertGetId(['email' => 'x@example.jp', 'password' => 'x', 'display_name' => '運営', ...$at]);

        expect(DB::table('kitchens')->orderBy('id')->pluck('name')->all())->toBe(['一', '二', '三', '四']);
        expect(DB::table('kitchens')->distinct()->pluck('status')->all())->toBe(['DRAFT']);
        expect(DB::table('operators')->where('id', $id)->value('disabled_at'))->toBeNull();
    });

    it('run の中では、状態の列を insert できる', function (): void {
        StateWrites::run(fn () => Kitchen::query()->insert([
            'notify_email' => 'a@example.jp', 'status' => 'PENDING_REVIEW', 'image_quota' => 5,
            'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]));

        $row = (array) DB::table('kitchens')->first();
        expect($row['status'])->toBe('PENDING_REVIEW')
            ->and($row['image_quota'])->toBe(5);
    });
});

describe('物理削除と soft delete', function () use ($rows): void {
    it('run の外で、:dataset は断り、行は残る', function (string $table, Closure $make, Closure $delete) use ($rows): void {
        $model = $make();
        $before = $rows($table);

        expect(fn () => $delete($model))->toThrow(LogicException::class, '決まった所の外で');
        expect($rows($table))->toBe($before);
    })->with([
        '運営者の delete' => ['operators', fn () => Operator::factory()->create(), fn (Operator $m) => $m->delete()],
        '運営者の deleteQuietly' => ['operators', fn () => Operator::factory()->create(), fn (Operator $m) => $m->deleteQuietly()],
        '運営者の forceDelete' => ['operators', fn () => Operator::factory()->create(), fn (Operator $m) => $m->forceDelete()],
        '運営者の destroy' => ['operators', fn () => Operator::factory()->create(), fn (Operator $m) => Operator::destroy($m->id)],
        '運営者のクエリビルダーの delete' => ['operators', fn () => Operator::factory()->create(), fn (Operator $m) => Operator::query()->whereKey($m->id)->delete()],
        '運営者のクエリビルダーの forceDelete' => ['operators', fn () => Operator::factory()->create(), fn (Operator $m) => Operator::query()->whereKey($m->id)->forceDelete()],
        '店の forceDelete' => ['kitchens', fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->forceDelete()],
        '店の forceDeleteQuietly' => ['kitchens', fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->forceDeleteQuietly()],
        '店の forceDestroy' => ['kitchens', fn () => Kitchen::factory()->create(), fn (Kitchen $m) => Kitchen::forceDestroy($m->id)],
        '店のクエリビルダーの forceDelete' => ['kitchens', fn () => Kitchen::factory()->create(), fn (Kitchen $m) => Kitchen::query()->whereKey($m->id)->forceDelete()],
        '店の deleteQuietly（soft delete）' => ['kitchens', fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->deleteQuietly()],
        'オーナーの forceDelete' => ['kitchen_accounts', fn () => KitchenAccount::factory()->create(), fn (KitchenAccount $m) => $m->forceDelete()],
        'オーナーのクエリビルダーの forceDelete' => ['kitchen_accounts', fn () => KitchenAccount::factory()->create(), fn (KitchenAccount $m) => KitchenAccount::query()->whereKey($m->id)->forceDelete()],
        'オーナーの deleteQuietly（soft delete）' => ['kitchen_accounts', fn () => KitchenAccount::factory()->create(), fn (KitchenAccount $m) => $m->deleteQuietly()],
    ]);

    it('run の外で forceDelete を断った後、run の中の delete は soft delete のまま', function (Closure $force): void {
        $kitchen = Kitchen::factory()->create();

        expect(fn () => $force($kitchen))->toThrow(LogicException::class);

        StateWrites::run(fn () => $kitchen->delete());

        expect(DB::table('kitchens')->where('id', $kitchen->id)->value('deleted_at'))->not->toBeNull();
    })->with([
        'forceDelete' => fn (Kitchen $k) => $k->forceDelete(),
        'forceDeleteQuietly' => fn (Kitchen $k) => $k->forceDeleteQuietly(),
    ]);

    it('run の中では、運営者の delete と、店・オーナーの forceDelete ができる', function (): void {
        $operator = Operator::factory()->create();
        $owner = KitchenAccount::factory()->create();
        $kitchen = $owner->kitchen;

        StateWrites::run(function () use ($operator, $owner, $kitchen): void {
            $operator->delete();
            $owner->forceDelete();
            $kitchen?->forceDelete();
        });

        expect(DB::table('operators')->count())->toBe(0)
            ->and(DB::table('kitchen_accounts')->count())->toBe(0)
            ->and(DB::table('kitchens')->count())->toBe(0);
    });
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
        '店の deleteQuietly' => [fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->deleteQuietly()],
        '店の forceDelete' => [fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->forceDelete()],
        '店の increment' => [fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->increment('image_quota')],
        '店の incrementQuietly' => [fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->incrementQuietly('image_quota')],
        '店の decrement' => [fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->decrement('image_quota')],
        '店の decrementQuietly' => [fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->decrementQuietly('image_quota')],
        '店の incrementEach' => [fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->incrementEach(['image_quota' => 1])],
        '店の decrementEachQuietly' => [fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->decrementEachQuietly(['image_quota' => 1])],
        '店の increment の extra' => [fn () => Kitchen::factory()->create(), fn (Kitchen $m) => $m->increment('business_weekdays', 1, ['name' => '別の店'])],
        'オーナーの delete' => [fn () => KitchenAccount::factory()->create(), fn (KitchenAccount $m) => $m->delete()],
        'オーナーの deleteQuietly' => [fn () => KitchenAccount::factory()->create(), fn (KitchenAccount $m) => $m->deleteQuietly()],
        '運営者の delete' => [fn () => Operator::factory()->create(), fn (Operator $m) => $m->delete()],
    ]);
});

describe('factory', function (): void {
    it(':dataset の factory は、run の外でも状態の列を指定して作れ、作った後は印が残らない', function (Closure $create, string $table, string $column, mixed $expected): void {
        $model = $create();

        expect(DB::table($table)->where('id', $model->getKey())->value($column))->toBe($expected)
            ->and(StateWrites::active())->toBeFalse();
    })->with([
        'Kitchen' => [fn () => Kitchen::factory()->create(['image_quota' => 7]), 'kitchens', 'image_quota', 7],
        'KitchenAccount' => [fn () => KitchenAccount::factory()->create(['disabled_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC')]), 'kitchen_accounts', 'disabled_at', '2026-12-01 00:00:00.000000'],
        'Operator' => [fn () => Operator::factory()->create(['disabled_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC')]), 'operators', 'disabled_at', '2026-12-01 00:00:00.000000'],
    ]);
});
