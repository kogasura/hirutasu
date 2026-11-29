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

it('staleNames: 渡した時刻が UTC でなくても、UTC にして比べる', function (): void {
    $heartbeat = app(Heartbeat::class);

    $this->travelTo(CarbonImmutable::parse('2026-11-29 03:00:00', 'UTC'));
    $heartbeat->beat('queue-work');
    $heartbeat->beat('cutoff');

    // JST の 12:04 は UTC の 03:04（線の内）
    expect($heartbeat->staleNames(CarbonImmutable::parse('2026-11-29 12:04:00', 'Asia/Tokyo')))->toBe([]);
});

it('staleNames: config に無い名前の行は見ない', function (): void {
    $heartbeat = app(Heartbeat::class);
    $heartbeat->beat('queue-work');
    $heartbeat->beat('cutoff');

    DB::table('cron_heartbeats')->insert(['name' => 'retired', 'last_success_at' => '2000-01-01 00:00:00.000000']);

    expect($heartbeat->staleNames())->toBe([]);
});

it('staleNames: config の形が違えば止める', function (mixed $heartbeats): void {
    config(['hirutasu.heartbeats' => $heartbeats]);

    expect(fn () => app(Heartbeat::class)->staleNames())->toThrow(LogicException::class);
})->with([
    'null' => [null],
    '分が文字列' => [['queue-work' => '5']],
    '分が 0' => [['queue-work' => 0]],
    '名前が無い' => [[5]],
]);
