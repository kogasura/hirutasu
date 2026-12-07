<?php

declare(strict_types=1);

use App\Domain\ServiceDay\ServiceDayStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\ServiceDay;
use App\Support\Kitchen\KitchenContext;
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

describe('店 A の文脈で', function (): void {
    beforeEach(function (): void {
        app(KitchenContext::class)->set($this->ownerA);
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
});
