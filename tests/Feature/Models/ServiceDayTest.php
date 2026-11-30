<?php

declare(strict_types=1);

use App\Domain\ServiceDay\ServiceDayStatus;
use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\ServiceDay;
use App\Support\Kitchen\KitchenContext;
use App\Support\Kitchen\KitchenContextMissing;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| お弁当の日のモデル（設計書 §10-3・§11-2 の 1・§11-2 の 7）。
| 店の持ち物なので店の文脈で絞って引く。状態の列（status）は StateWrites::run の中でしか書けない。
| 行は DB に直に足す（factory はまだ無い）。
*/

beforeEach(function (): void {
    $this->kitchenA = Kitchen::factory()->create();
    $this->kitchenB = Kitchen::factory()->create();
    $this->ownerA = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchenA->id]);

    $row = fn (int $kitchenId): array => [
        'kitchen_id' => $kitchenId,
        'service_date' => '2026-12-10',
        'cutoff_at' => '2026-12-09 03:00:00.000000',
        'created_at' => '2026-12-06 00:00:00.000000',
        'updated_at' => '2026-12-06 00:00:00.000000',
    ];

    $this->dayA = DB::table('service_days')->insertGetId($row($this->kitchenA->id));
    $this->dayB = DB::table('service_days')->insertGetId($row($this->kitchenB->id));
});

// 表の 1 行を、cast を通さずに DB から読む
function serviceDayRaw(int $id): array
{
    return (array) DB::table('service_days')->where('id', $id)->first();
}

it('店の文脈が無いと引けない', function (): void {
    expect(fn () => ServiceDay::query()->get())->toThrow(KitchenContextMissing::class);
});

describe('店 A の文脈で', function (): void {
    beforeEach(function (): void {
        app(KitchenContext::class)->set($this->ownerA);
    });

    it('文脈の店の行だけが出て、列は型のとおりに読める', function (): void {
        $days = ServiceDay::query()->get();

        expect($days->pluck('id')->all())->toBe([$this->dayA]);

        $day = $days->firstOrFail();
        expect($day->kitchen_id)->toBe($this->kitchenA->id)
            ->and($day->status)->toBe(ServiceDayStatus::Open)
            ->and(JstDate::dateOf($day->service_date))->toBe('2026-12-10')
            ->and($day->cutoff_at->equalTo(CarbonImmutable::parse('2026-12-09 12:00:00', 'Asia/Tokyo')))->toBeTrue();
    });

    it('作ると kitchen_id に文脈の店の id が入り、service_date は JST の日付・cutoff_at は UTC で書く', function (): void {
        $day = new ServiceDay;
        // JST の 2026-12-11 00:00 は UTC では前の日。締切は JST の前日 12:00
        $day->forceFill([
            'service_date' => CarbonImmutable::parse('2026-12-11 00:00:00', 'Asia/Tokyo'),
            'cutoff_at' => CarbonImmutable::parse('2026-12-10 12:00:00.123456', 'Asia/Tokyo'),
        ])->save();

        expect(serviceDayRaw($day->id))->toMatchArray([
            'kitchen_id' => $this->kitchenA->id,
            'service_date' => '2026-12-11',
            'status' => 'OPEN',
            'cutoff_at' => '2026-12-10 03:00:00.123456',
        ]);
    });

    it('run の外で status を入れて save すると断り、DB は変わらない', function (): void {
        $day = ServiceDay::query()->findOrFail($this->dayA);
        $before = serviceDayRaw($this->dayA);

        $day->status = ServiceDayStatus::Closed;

        expect(fn () => $day->save())->toThrow(LogicException::class, '状態の列（status）は、決まった所でしか書き換えられません。');
        expect(serviceDayRaw($this->dayA))->toBe($before);
    });

    it('run の外で status を持つ行を新しく作ると断る', function (): void {
        $day = new ServiceDay;
        $day->forceFill(['service_date' => '2026-12-11', 'cutoff_at' => '2026-12-10 03:00:00', 'status' => ServiceDayStatus::Open]);

        expect(fn () => $day->save())->toThrow(LogicException::class, '状態の列（status）');
        expect(DB::table('service_days')->count())->toBe(2);
    });

    it('run の外で、一括の書き換えで status を書くと断る', function (Closure $write, string $method): void {
        $before = serviceDayRaw($this->dayA);

        expect(fn () => $write($this->dayA, $this->kitchenA->id))
            ->toThrow(LogicException::class, "状態の列を持つ ServiceDay は、決まった所の外で {$method} できません。");
        expect(serviceDayRaw($this->dayA))->toBe($before)
            ->and(DB::table('service_days')->count())->toBe(2);
    })->with([
        'update' => [fn (int $dayId) => ServiceDay::query()->whereKey($dayId)->update(['status' => 'CLOSED']), 'update'],
        // 計画 A-1 の作り方（重なれば何もしない upsert）も run の中でだけ書ける
        'upsert' => [fn (int $dayId, int $kitchenId) => ServiceDay::query()->upsert(
            [['kitchen_id' => $kitchenId, 'service_date' => '2026-12-10', 'cutoff_at' => '2026-12-09 03:00:00']],
            ['kitchen_id', 'service_date'],
            ['id'],
        ), 'upsert'],
        'insert' => [fn (int $dayId, int $kitchenId) => ServiceDay::query()->insert(
            ['kitchen_id' => $kitchenId, 'service_date' => '2026-12-12', 'status' => 'OPEN', 'cutoff_at' => '2026-12-11 03:00:00'],
        ), 'insert'],
    ]);

    it('run の中では status を進めて save できる', function (): void {
        $day = ServiceDay::query()->findOrFail($this->dayA);

        StateWrites::run(function () use ($day): void {
            $day->status = ServiceDayStatus::Closed;
            $day->save();
        });

        expect(serviceDayRaw($this->dayA)['status'])->toBe('CLOSED')
            ->and(ServiceDay::query()->findOrFail($this->dayA)->status)->toBe(ServiceDayStatus::Closed);
    });
});
