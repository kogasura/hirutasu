<?php

declare(strict_types=1);

use App\Support\Heartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['hirutasu.heartbeats' => ['queue-work' => 5, 'cutoff' => 30]]);
});

it('beat で行ができ、2 回目は時刻が進む（アプリのタイムゾーンによらず UTC で書く）', function (): void {
    // アプリのタイムゾーンを JST にしても、UTC で書くことを見る
    date_default_timezone_set('Asia/Tokyo');
    config(['app.timezone' => 'Asia/Tokyo']);

    try {
        $heartbeat = app(Heartbeat::class);

        // JST の 12:00:00.123456 は UTC の 03:00:00.123456
        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00:00.123456', 'Asia/Tokyo'));
        $heartbeat->beat('queue-work');

        expect(DB::table('cron_heartbeats')->where('name', 'queue-work')->value('last_success_at'))
            ->toBe('2026-11-29 03:00:00.123456');

        $this->travelTo(CarbonImmutable::parse('2026-11-29 03:01:30.000001', 'UTC'));
        $heartbeat->beat('queue-work');

        expect(DB::table('cron_heartbeats')->count())->toBe(1)
            ->and(DB::table('cron_heartbeats')->where('name', 'queue-work')->value('last_success_at'))
            ->toBe('2026-11-29 03:01:30.000001');
    } finally {
        date_default_timezone_set('UTC');
        config(['app.timezone' => 'UTC']);
    }
});

it('staleNames: 行が無い名前は古いとして出す', function (): void {
    expect(app(Heartbeat::class)->staleNames())->toBe(['queue-work', 'cutoff']);
});

it('staleNames: 線ちょうどは新しい・線を 1 マイクロ秒でも越えると古い', function (): void {
    $heartbeat = app(Heartbeat::class);

    $this->travelTo(CarbonImmutable::parse('2026-11-29 03:00:00', 'UTC'));
    $heartbeat->beat('queue-work');
    $heartbeat->beat('cutoff');

    $now = CarbonImmutable::parse('2026-11-29 03:05:00', 'UTC');
    expect($heartbeat->staleNames($now))->toBe([]);

    $now = CarbonImmutable::parse('2026-11-29 03:05:00.000001', 'UTC');
    expect($heartbeat->staleNames($now))->toBe(['queue-work']);

    $now = CarbonImmutable::parse('2026-11-29 03:30:00.000001', 'UTC');
    expect($heartbeat->staleNames($now))->toBe(['queue-work', 'cutoff']);
});
