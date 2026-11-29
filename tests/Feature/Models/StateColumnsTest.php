<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| 状態の列を書く所を 1 つにする（設計書 §11-2 の 7）。
| StateWrites::run の外では、save・forceFill・一括の書き換えで状態の列を書けない。中では書ける。
*/

// 表の 1 行を、cast を通さずに DB から読む
$raw = fn (string $table, int $id): array => (array) DB::table($table)->where('id', $id)->first();

describe('店（Kitchen）の状態の列', function () use ($raw): void {
    it('run の外で、属性に入れて save すると断り、DB は変わらない', function () use ($raw): void {
        $kitchen = Kitchen::factory()->create();
        $before = $raw('kitchens', $kitchen->id);

        $kitchen->status = KitchenStatus::Approved;
        $kitchen->approved_via = ApprovedVia::Auto;

        expect(fn () => $kitchen->save())->toThrow(LogicException::class, '状態の列（status・approved_via）は、決まった所でしか書き換えられません。');
        expect($raw('kitchens', $kitchen->id))->toBe($before);
    });

    it('run の外で、:dataset を forceFill して save すると断る', function (string $column, mixed $value) use ($raw): void {
        $kitchen = Kitchen::factory()->create();
        $before = $raw('kitchens', $kitchen->id);

        expect(fn () => $kitchen->forceFill([$column => $value])->save())->toThrow(LogicException::class, "状態の列（{$column}）");
        expect($raw('kitchens', $kitchen->id))->toBe($before);
    })->with([
        'status' => ['status', KitchenStatus::Rejected],
        'approved_via' => ['approved_via', ApprovedVia::Operator],
        'published_at' => ['published_at', CarbonImmutable::parse('2026-12-01 00:00:00')],
        'suspended_at' => ['suspended_at', CarbonImmutable::parse('2026-12-01 00:00:00')],
        'image_quota' => ['image_quota', 100],
        'deleted_at' => ['deleted_at', CarbonImmutable::parse('2026-12-01 00:00:00')],
    ]);

    it('run の外で、状態の列を持つ店を新しく作ると断る', function (): void {
        $kitchen = Kitchen::factory()->make();

        expect(fn () => $kitchen->save())->toThrow(LogicException::class, '状態の列（status）');
        expect(DB::table('kitchens')->count())->toBe(0);
    });

    it('モデルの update は、状態の列を一括代入では受けず、外しても run の外なら断る', function () use ($raw): void {
        $kitchen = Kitchen::factory()->create();
        $before = $raw('kitchens', $kitchen->id);

        expect(fn () => $kitchen->update(['status' => KitchenStatus::Rejected]))->toThrow(MassAssignmentException::class);
        expect(fn () => Model::unguarded(fn () => $kitchen->update(['status' => KitchenStatus::Rejected])))
            ->toThrow(LogicException::class, '状態の列（status）');
        expect($raw('kitchens', $kitchen->id))->toBe($before);
    });

    it('run の外で、クエリビルダーの update に状態の列（:dataset）を渡すと断る', function (string $column) use ($raw): void {
        $kitchen = Kitchen::factory()->create();
        $before = $raw('kitchens', $kitchen->id);

        expect(fn () => Kitchen::query()->whereKey($kitchen->id)->update([$column => 'REJECTED', 'name' => '別の店']))
            ->toThrow(LogicException::class, '状態の列を持つ Kitchen は、決まった所の外で update できません。');
        expect($raw('kitchens', $kitchen->id))->toBe($before);
    })->with([
        'そのまま' => 'status',
        '表の名前つき' => 'kitchens.status',
        '大文字' => 'STATUS',
        'backtick つき' => '`status`',
        'JSON の道' => 'kitchens.status->x',
    ]);

    it('run の外で、クエリビルダーの :dataset は列によらず断る', function (Closure $write) use ($raw): void {
        $kitchen = Kitchen::factory()->create();
        $before = $raw('kitchens', $kitchen->id);

        expect(fn () => $write($kitchen))->toThrow(LogicException::class, '状態の列を持つ Kitchen は、決まった所の外で');
        expect($raw('kitchens', $kitchen->id))->toBe($before);
    })->with([
        'increment' => fn (Kitchen $k) => Kitchen::query()->whereKey($k->id)->increment('image_quota'),
        'decrement' => fn (Kitchen $k) => Kitchen::query()->whereKey($k->id)->decrement('image_quota'),
        'incrementEach' => fn (Kitchen $k) => Kitchen::query()->whereKey($k->id)->incrementEach(['image_quota' => 1]),
        'decrementEach' => fn (Kitchen $k) => Kitchen::query()->whereKey($k->id)->decrementEach(['image_quota' => 1]),
        'touch' => fn (Kitchen $k) => Kitchen::query()->whereKey($k->id)->touch(),
        'upsert' => fn (Kitchen $k) => Kitchen::query()->upsert([['id' => $k->id, 'name' => '別の店', 'notify_email' => 'x@example.jp']], ['id'], ['name']),
        'updateOrInsert' => fn (Kitchen $k) => Kitchen::query()->updateOrInsert(['id' => $k->id], ['name' => '別の店']),
        'モデルの increment' => fn (Kitchen $k) => $k->increment('image_quota'),
        'モデルの incrementQuietly' => fn (Kitchen $k) => $k->incrementQuietly('image_quota'),
        'モデルの decrement' => fn (Kitchen $k) => $k->decrement('image_quota'),
        'soft delete' => fn (Kitchen $k) => $k->delete(),
        'クエリビルダーの soft delete' => fn (Kitchen $k) => Kitchen::query()->whereKey($k->id)->delete(),
    ]);

    it('run の中では、save・forceFill・一括の書き換えで状態の列を書ける', function () use ($raw): void {
        $kitchen = Kitchen::factory()->create();

        StateWrites::run(function () use ($kitchen): void {
            $kitchen->status = KitchenStatus::Approved;
            $kitchen->approved_via = ApprovedVia::Auto;
            $kitchen->save();
            $kitchen->forceFill(['published_at' => CarbonImmutable::parse('2026-12-01 00:00:00')])->save();
            Model::unguarded(fn () => $kitchen->update(['image_quota' => 60]));
            Kitchen::query()->whereKey($kitchen->id)->update(['kitchens.status' => KitchenStatus::Suspended->value, 'suspended_at' => '2026-12-02 00:00:00']);
            $kitchen->increment('image_quota');
            Kitchen::query()->whereKey($kitchen->id)->increment('image_quota', 2);
        });

        $row = $raw('kitchens', $kitchen->id);
        expect($row['status'])->toBe('SUSPENDED');
        expect($row['approved_via'])->toBe('AUTO');
        expect($row['published_at'])->toBe('2026-12-01 00:00:00.000000');
        expect($row['suspended_at'])->toBe('2026-12-02 00:00:00.000000');
        expect($row['image_quota'])->toBe(63);

        StateWrites::run(fn () => $kitchen->delete());
        expect(Kitchen::query()->find($kitchen->id))->toBeNull();

        StateWrites::run(fn () => $kitchen->restore());
        expect(Kitchen::query()->find($kitchen->id))->not->toBeNull();
    });

    it('守らない列は run の外でも書ける', function () use ($raw): void {
        $kitchen = Kitchen::factory()->create();

        $kitchen->name = 'ひるた弁当';
        $kitchen->save();
        $kitchen->forceFill(['phone' => '03-1234-5678', 'notify_emails_cc' => ['cc@example.jp']])->save();
        Kitchen::query()->whereKey($kitchen->id)->update(['address' => '長野県木曽郡']);

        $row = $raw('kitchens', $kitchen->id);
        expect($row['name'])->toBe('ひるた弁当');
        expect($row['phone'])->toBe('03-1234-5678');
        expect($row['address'])->toBe('長野県木曽郡');
        expect(Kitchen::query()->findOrFail($kitchen->id)->notify_emails_cc)->toBe(['cc@example.jp']);
    });

    it('状態の列を書き換えずに save しても断らない', function (): void {
        $kitchen = Kitchen::factory()->create();
        $kitchen->status = KitchenStatus::Draft;

        expect($kitchen->save())->toBeTrue();
    });
});

describe('印（StateWrites）', function (): void {
    it('run の外では印が無く、中では立ち、終わると外れる', function (): void {
        expect(StateWrites::active())->toBeFalse();
        expect(StateWrites::run(fn () => StateWrites::active()))->toBeTrue();
        expect(StateWrites::active())->toBeFalse();
        expect(StateWrites::run(fn () => 42))->toBe(42);
    });

    it('入れ子の run では、内側が終わっても外側の印は残る', function (): void {
        $kitchen = Kitchen::factory()->create();

        StateWrites::run(function () use ($kitchen): void {
            StateWrites::run(fn () => null);

            expect(StateWrites::active())->toBeTrue();
            $kitchen->forceFill(['image_quota' => 70])->save();
        });

        expect(StateWrites::active())->toBeFalse();
        expect(Kitchen::query()->findOrFail($kitchen->id)->image_quota)->toBe(70);
    });

    it('fn が例外を投げても印は外れ、その後の書き換えは断る', function (): void {
        $kitchen = Kitchen::factory()->create();

        expect(fn () => StateWrites::run(function (): never {
            throw new RuntimeException('途中の失敗');
        }))->toThrow(RuntimeException::class, '途中の失敗');

        expect(StateWrites::active())->toBeFalse();
        expect(fn () => $kitchen->forceFill(['image_quota' => 70])->save())->toThrow(LogicException::class);
    });

    it('内側の run の例外を外側で受けても、外側の印は残る', function (): void {
        StateWrites::run(function (): void {
            try {
                StateWrites::run(function (): never {
                    throw new RuntimeException('内側の失敗');
                });
            } catch (RuntimeException) {
                // 受けて続ける
            }

            expect(StateWrites::active())->toBeTrue();
        });

        expect(StateWrites::active())->toBeFalse();
    });
});

describe('オーナー（KitchenAccount）の状態の列', function () use ($raw): void {
    it('run の外で、:dataset を書き換えて save すると断り、DB は変わらない', function (string $column, Closure $value) use ($raw): void {
        $owner = KitchenAccount::factory()->create();
        $before = $raw('kitchen_accounts', $owner->id);

        expect(fn () => $owner->forceFill([$column => $value()])->save())->toThrow(LogicException::class, "状態の列（{$column}）");
        expect($raw('kitchen_accounts', $owner->id))->toBe($before);
    })->with([
        'kitchen_id' => ['kitchen_id', fn () => Kitchen::factory()->create()->id],
        'disabled_at' => ['disabled_at', fn () => CarbonImmutable::parse('2026-12-01 00:00:00')],
        'deleted_at' => ['deleted_at', fn () => CarbonImmutable::parse('2026-12-01 00:00:00')],
    ]);

    it('run の外で、soft delete・クエリビルダーの update は断る', function () use ($raw): void {
        $owner = KitchenAccount::factory()->create();
        $before = $raw('kitchen_accounts', $owner->id);

        expect(fn () => $owner->delete())->toThrow(LogicException::class, '状態の列を持つ KitchenAccount は、決まった所の外で update できません。');
        expect(fn () => KitchenAccount::query()->whereKey($owner->id)->update(['disabled_at' => '2026-12-01 00:00:00']))->toThrow(LogicException::class);
        expect(fn () => KitchenAccount::query()->whereKey($owner->id)->update(['kitchen_id' => $owner->kitchen_id]))->toThrow(LogicException::class);
        expect($raw('kitchen_accounts', $owner->id))->toBe($before);
    });

    it('run の外で、店を付けた新しいオーナーを作ると断る', function (): void {
        $owner = KitchenAccount::factory()->make();

        expect(fn () => $owner->save())->toThrow(LogicException::class, '状態の列（kitchen_id）');
        expect(DB::table('kitchen_accounts')->count())->toBe(0);
    });

    it('run の中では書け、守らない列は外でも書ける', function () use ($raw): void {
        $owner = KitchenAccount::factory()->create();
        $other = Kitchen::factory()->create();

        $owner->forceFill(['email' => 'new@example.jp', 'last_login_at' => CarbonImmutable::parse('2026-12-01 00:00:00')])->save();
        StateWrites::run(function () use ($owner, $other): void {
            $owner->forceFill(['kitchen_id' => $other->id, 'disabled_at' => CarbonImmutable::parse('2026-12-02 00:00:00')])->save();
        });

        $row = $raw('kitchen_accounts', $owner->id);
        expect($row['email'])->toBe('new@example.jp');
        expect($row['last_login_at'])->toBe('2026-12-01 00:00:00.000000');
        expect($row['kitchen_id'])->toBe($other->id);
        expect($row['disabled_at'])->toBe('2026-12-02 00:00:00.000000');

        StateWrites::run(fn () => $owner->delete());
        expect(KitchenAccount::query()->find($owner->id))->toBeNull();
    });
});

describe('運営者（Operator）の状態の列', function () use ($raw): void {
    it('run の外で、disabled_at を save・クエリビルダーの update で書くと断る', function () use ($raw): void {
        $operator = Operator::factory()->create();
        $before = $raw('operators', $operator->id);

        expect(fn () => $operator->forceFill(['disabled_at' => CarbonImmutable::parse('2026-12-01 00:00:00')])->save())
            ->toThrow(LogicException::class, '状態の列（disabled_at）');
        expect(fn () => Operator::query()->whereKey($operator->id)->update(['disabled_at' => '2026-12-01 00:00:00']))
            ->toThrow(LogicException::class, '状態の列を持つ Operator は、決まった所の外で update できません。');
        expect($raw('operators', $operator->id))->toBe($before);
    });

    it('run の中では書け、守らない列は外でも書ける', function () use ($raw): void {
        $operator = Operator::factory()->create();

        $operator->forceFill(['display_name' => '運営 二郎', 'last_login_at' => CarbonImmutable::parse('2026-12-01 00:00:00')])->save();
        StateWrites::run(fn () => Operator::query()->whereKey($operator->id)->update(['disabled_at' => '2026-12-02 00:00:00']));

        $row = $raw('operators', $operator->id);
        expect($row['display_name'])->toBe('運営 二郎');
        expect($row['last_login_at'])->toBe('2026-12-01 00:00:00.000000');
        expect($row['disabled_at'])->toBe('2026-12-02 00:00:00.000000');
    });
});

describe('埋められない属性', function (): void {
    it('黙って捨てる設定は切ってあり、$fillable に無い属性を fill に渡すと、捨てずに例外にする', function (): void {
        expect(Model::preventsSilentlyDiscardingAttributes())->toBeTrue();

        $model = new class extends Model
        {
            protected $fillable = ['name'];
        };

        expect(fn () => $model->fill(['name' => 'a', 'unknown' => 'b']))->toThrow(MassAssignmentException::class, 'unknown');
    });
});

describe('オーナーと運営者の、モデルの update・increment・touch', function () use ($raw): void {
    it(':dataset のモデルの update は状態の列を一括代入では受けず、run の外なら断り、中では書ける', function (Closure $make, string $table, string $column) use ($raw): void {
        $model = $make();
        $before = $raw($table, $model->id);

        expect(fn () => $model->update([$column => '2026-12-01 00:00:00']))->toThrow(MassAssignmentException::class);
        expect(fn () => Model::unguarded(fn () => $model->update([$column => '2026-12-01 00:00:00'])))
            ->toThrow(LogicException::class, "状態の列（{$column}）");
        expect($raw($table, $model->id))->toBe($before);

        StateWrites::run(fn () => Model::unguarded(fn () => $model->update([$column => CarbonImmutable::parse('2026-12-02 00:00:00')])));
        expect($raw($table, $model->id)[$column])->toBe('2026-12-02 00:00:00.000000');
    })->with([
        'KitchenAccount' => [fn () => KitchenAccount::factory()->create(), 'kitchen_accounts', 'disabled_at'],
        'Operator' => [fn () => Operator::factory()->create(), 'operators', 'disabled_at'],
    ]);

    it(':dataset のクエリビルダーの increment・touch は、run の外なら列によらず断る', function (Closure $make, string $table, string $class, string $column) use ($raw): void {
        $model = $make();
        $before = $raw($table, $model->id);
        $name = class_basename($class);

        expect(fn () => $class::query()->whereKey($model->id)->increment($column))
            ->toThrow(LogicException::class, "状態の列を持つ {$name} は、決まった所の外で increment できません。");
        expect(fn () => $class::query()->whereKey($model->id)->touch())
            ->toThrow(LogicException::class, "状態の列を持つ {$name} は、決まった所の外で touch できません。");
        expect($raw($table, $model->id))->toBe($before);

        $this->travel(1)->minutes();
        StateWrites::run(fn () => $class::query()->whereKey($model->id)->touch());
        expect($raw($table, $model->id)['updated_at'])->not->toBe($before['updated_at']);
    })->with([
        'KitchenAccount' => [fn () => KitchenAccount::factory()->create(), 'kitchen_accounts', KitchenAccount::class, 'kitchen_id'],
        'Operator' => [fn () => Operator::factory()->create(), 'operators', Operator::class, 'id'],
    ]);
});
