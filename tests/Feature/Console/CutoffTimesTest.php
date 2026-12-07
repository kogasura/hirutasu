<?php

declare(strict_types=1);

use App\Models\Kitchen;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| hirutasu:cutoff-times（D-67・計画 docs/plan/shop-cutoff.md の C-9）。デプロイが SSH で読み、出さない窓を作る。
| 店の決まりの時刻と、今の 30 分前から 48 時間先までの OPEN の行の締切を、JST の "HH:MM" で重ねずに早い順に出す。
*/

/**
 * お弁当の日の行を足す（締切は UTC）。
 */
function cutoffTimesDay(Kitchen $kitchen, string $date, string $cutoffAtUtc, string $status = 'OPEN'): void
{
    DB::table('service_days')->insert([
        'kitchen_id' => $kitchen->id,
        'service_date' => $date,
        'status' => $status,
        'cutoff_at' => $cutoffAtUtc,
        'created_at' => '2026-11-30 00:00:00.000000',
        'updated_at' => '2026-11-30 00:00:00.000000',
    ]);
}

it('店の決まりと近くの OPEN の行の締切を、JST の時刻で重ねずに出す（範囲の外と CLOSED の行は入れない）', function (): void {
    // 今は UTC 2026-12-01 05:00（JST 14:00）
    $this->travelTo(CarbonImmutable::parse('2026-12-01 05:00:00', 'UTC'));
    $kitchen = Kitchen::factory()->create();
    // 既定（前日 12:00）の店が 2 つ。時刻は 1 行にする
    Kitchen::factory()->create();
    Kitchen::factory()->create()->forceFill(['cutoff_days_before' => 0, 'cutoff_minute' => 540])->save();

    // 入れる: 既定の時刻と同じ（JST 12:00）・30 分前ちょうど（JST 13:30）・48 時間先ちょうど（JST 14:00）・JST 17:30
    cutoffTimesDay($kitchen, '2026-12-03', '2026-12-02 03:00:00.000000');
    cutoffTimesDay($kitchen, '2026-12-02', '2026-12-01 04:30:00.000000');
    cutoffTimesDay($kitchen, '2026-12-05', '2026-12-03 05:00:00.000000');
    cutoffTimesDay($kitchen, '2026-12-04', '2026-12-01 08:30:00.000000');
    // 入れない: 31 分前（JST 13:29）・48 時間を越える（JST 14:30）・CLOSED（JST 15:00）
    cutoffTimesDay($kitchen, '2026-12-01', '2026-12-01 04:29:00.000000');
    cutoffTimesDay($kitchen, '2026-12-06', '2026-12-03 05:30:00.000000');
    cutoffTimesDay($kitchen, '2026-12-07', '2026-12-02 06:00:00.000000', 'CLOSED');

    expect(Artisan::call('hirutasu:cutoff-times'))->toBe(0)
        ->and(Artisan::output())->toBe("09:00\n12:00\n13:30\n14:00\n17:30\n");
});
