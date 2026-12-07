<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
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
        'published_at' => ['published_at', CarbonImmutable::parse('2026-12-01 00:00:00')],
    ]);

    it('run の外で、状態の列を持つ店を新しく作ると断る', function (): void {
        $kitchen = Kitchen::factory()->make();

        expect(fn () => $kitchen->save())->toThrow(LogicException::class, '状態の列（status）');
        expect(DB::table('kitchens')->count())->toBe(0);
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
    ]);

    it('run の外で、クエリビルダーの :dataset は列によらず断る', function (Closure $write) use ($raw): void {
        $kitchen = Kitchen::factory()->create();
        $before = $raw('kitchens', $kitchen->id);

        expect(fn () => $write($kitchen))->toThrow(LogicException::class, '状態の列を持つ Kitchen は、決まった所の外で');
        expect($raw('kitchens', $kitchen->id))->toBe($before);
    })->with([
        'increment' => fn (Kitchen $k) => Kitchen::query()->whereKey($k->id)->increment('image_quota'),
        'upsert' => fn (Kitchen $k) => Kitchen::query()->upsert([['id' => $k->id, 'name' => '別の店', 'notify_email' => 'x@example.jp']], ['id'], ['name']),
        'soft delete' => fn (Kitchen $k) => $k->delete(),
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
});

describe('オーナー（KitchenAccount）の状態の列', function () use ($raw): void {
    it('run の外で、:dataset を書き換えて save すると断り、DB は変わらない', function (string $column, Closure $value) use ($raw): void {
        $owner = KitchenAccount::factory()->create();
        $before = $raw('kitchen_accounts', $owner->id);

        expect(fn () => $owner->forceFill([$column => $value()])->save())->toThrow(LogicException::class, "状態の列（{$column}）");
        expect($raw('kitchen_accounts', $owner->id))->toBe($before);
    })->with([
        'kitchen_id' => ['kitchen_id', fn () => Kitchen::factory()->create()->id],
    ]);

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
});
