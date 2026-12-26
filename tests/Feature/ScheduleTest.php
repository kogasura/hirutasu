<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * スケジュールから、コマンドの行に $needle を含む物を 1 つだけ取る。
 */
function scheduledEvent(string $needle): Event
{
    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        fn (Event $event): bool => str_contains((string) $event->command, $needle),
    ));

    expect($events)->toHaveCount(1);

    return $events[0];
}

it('queue:work を毎分・外に出して・重ねずに（ロック 2 分）動かす', function (): void {
    $event = scheduledEvent('queue:work');

    expect($event->command)->toEndWith('queue:work --stop-when-empty --max-time=50')
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->runInBackground)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(2)
        ->and($event->evenInMaintenanceMode)->toBeFalse();
});

it('queue:prune-failed を毎日 JST の 04:30 に動かす', function (): void {
    $event = scheduledEvent('queue:prune-failed');

    expect($event->command)->toEndWith('queue:prune-failed --hours=720')
        ->and($event->expression)->toBe('30 4 * * *')
        ->and($event->timezone)->toBe('Asia/Tokyo')
        ->and($event->evenInMaintenanceMode)->toBeFalse();
});

it('hirutasu:kitchen-signups-prune を毎日 JST の 04:40 に、外に出して・重ねずに（ロック 10 分）動かす', function (): void {
    $event = scheduledEvent('hirutasu:kitchen-signups-prune');

    expect($event->expression)->toBe('40 4 * * *')
        ->and($event->timezone)->toBe('Asia/Tokyo')
        ->and($event->runInBackground)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(10);
});

it('queue:work が成功したら queue-work の心拍を打つ', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-29 03:00:00', 'UTC'));
    scheduledEvent('queue:work')->finish(app(), 0);

    expect(DB::table('cron_heartbeats')->where('name', 'queue-work')->value('last_success_at'))
        ->toBe('2026-11-29 03:00:00.000000');
});

it('queue:work が失敗したら心拍を打たない', function (): void {
    scheduledEvent('queue:work')->finish(app(), 1);

    expect(DB::table('cron_heartbeats')->count())->toBe(0);
});

it('hirutasu:cache-prune は期限の切れた cache の行だけを消し、毎時に回る', function (): void {
    DB::table('cache')->insert([
        ['key' => 'old', 'value' => 'x', 'expiration' => time() - 10],
        ['key' => 'new', 'value' => 'x', 'expiration' => time() + 3600],
    ]);
    DB::table('cache_locks')->insert([
        ['key' => 'old-lock', 'owner' => 'a', 'expiration' => time() - 10],
        ['key' => 'new-lock', 'owner' => 'a', 'expiration' => time() + 3600],
    ]);

    $this->artisan('hirutasu:cache-prune')->assertSuccessful();

    expect(DB::table('cache')->pluck('key')->all())->toBe(['new'])
        ->and(DB::table('cache_locks')->pluck('key')->all())->toBe(['new-lock']);

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e): bool => str_contains((string) $e->command, 'hirutasu:cache-prune'));
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->runInBackground)->toBeTrue();
});

it('hirutasu:cutoff を毎分・外に出して・重ねずに（ロック 2 分）、queue:work と order-sweep より後に動かし、成功したら cutoff の心拍を打つ', function (): void {
    $event = scheduledEvent('hirutasu:cutoff');

    expect($event->command)->toEndWith('hirutasu:cutoff')
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->runInBackground)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(2)
        ->and($event->evenInMaintenanceMode)->toBeFalse();

    $commands = array_map(static fn (Event $e): string => (string) $e->command, array_values(app(Schedule::class)->events()));
    $position = static fn (string $needle): int|string|null => array_key_first(array_filter($commands, static fn (string $c): bool => str_contains($c, $needle)));
    expect($position('hirutasu:cutoff'))->toBeGreaterThan($position('queue:work'))
        ->and($position('hirutasu:cutoff'))->toBeGreaterThan($position('hirutasu:order-sweep'))
        ->and(config('hirutasu.heartbeats'))->toHaveKey('cutoff', 10);

    $this->travelTo(CarbonImmutable::parse('2026-12-23 00:00:00', 'UTC'));
    $event->finish(app(), 0);
    expect(DB::table('cron_heartbeats')->where('name', 'cutoff')->value('last_success_at'))->toBe('2026-12-23 00:00:00.000000');
});

it('hirutasu:capture を毎分・外に出して・重ねずに（ロック 2 分）、締めの後に動かし、成功したら capture の心拍を打つ', function (): void {
    $event = scheduledEvent('hirutasu:capture');

    expect($event->command)->toEndWith('hirutasu:capture')
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->runInBackground)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(2)
        ->and($event->evenInMaintenanceMode)->toBeFalse();

    $events = array_values(app(Schedule::class)->events());
    expect(array_search($event, $events, true))->toBeGreaterThan(array_search(scheduledEvent('hirutasu:cutoff'), $events, true))
        ->and(config('hirutasu.heartbeats'))->toHaveKey('capture', 10);

    $this->travelTo(CarbonImmutable::parse('2026-12-23 00:00:00', 'UTC'));
    $event->finish(app(), 0);
    expect(DB::table('cron_heartbeats')->where('name', 'capture')->value('last_success_at'))->toBe('2026-12-23 00:00:00.000000');
});
