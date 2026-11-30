<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

/*
| hirutasu:deploy-idle（設計書 §9-4 の 5）。デプロイがメンテナンスの間に呼び、終了コードで待つかを決める。
| 0: 動いているタスクが無い。1: ある。2: 確かめられない。
| 本番と同じく、スケジューラのロックを database の cache（cache_locks）に置く。
*/

beforeEach(function (): void {
    config(['cache.default' => 'database']);
    app('cache')->forgetDriver('database');
    $this->travelTo(CarbonImmutable::parse('2026-11-30 03:00:00', 'UTC'));
});

/**
 * スケジュールの event を 1 つ取る（コマンドの行に $needle を含む物）。
 */
function deployIdleEvent(string $needle): Event
{
    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        fn (Event $event): bool => str_contains((string) $event->command, $needle),
    ));

    expect($events)->toHaveCount(1);

    return $events[0];
}

/**
 * ロックの表に、期限 $expiration（UNIX 秒）の行を足す。キーには cache の頭を付ける。
 */
function deployIdleInsertLock(string $name, int $expiration): void
{
    $prefix = config('cache.prefix');
    assert(is_string($prefix));

    DB::table('cache_locks')->insert(['key' => $prefix.$name, 'owner' => 'test', 'expiration' => $expiration]);
}

it('ロックが無ければ 0 を返す', function (): void {
    $this->artisan('hirutasu:deploy-idle')
        ->expectsOutputToContain('0 個')
        ->assertExitCode(0);
});

it('スケジューラが取ったロック（期限の切れていない物）があれば 1 を返し、キーの名前は出さない', function (): void {
    $event = deployIdleEvent('queue:work');
    expect($event->mutex->create($event))->toBeTrue();

    $this->artisan('hirutasu:deploy-idle')
        ->expectsOutputToContain('1 個')
        ->doesntExpectOutputToContain('schedule-')
        ->assertExitCode(1);

    // タスクが終わってロックを外せば 0
    $event->mutex->forget($event);

    $this->artisan('hirutasu:deploy-idle')->assertExitCode(0);
});

it('ロックを 2 つ持てば 2 個と数える（終了コードは 1）', function (): void {
    foreach (['queue:work', 'hirutasu:cache-prune'] as $needle) {
        $event = deployIdleEvent($needle);
        expect($event->mutex->create($event))->toBeTrue();
    }

    $this->artisan('hirutasu:deploy-idle')
        ->expectsOutputToContain('2 個')
        ->assertExitCode(1);
});

it('期限の切れたロックは数えない（期限がちょうど今の物も切れている）', function (): void {
    $now = CarbonImmutable::now()->getTimestamp();
    $name = deployIdleEvent('queue:work')->mutexName();

    deployIdleInsertLock($name, $now);
    deployIdleInsertLock($name.'-old', $now - 60);

    $this->artisan('hirutasu:deploy-idle')->assertExitCode(0);

    // 1 秒先なら、まだ動いている
    DB::table('cache_locks')->update(['expiration' => $now + 1]);

    $this->artisan('hirutasu:deploy-idle')->assertExitCode(1);
});

it('ほかのキーのロックとレート制限は数えない', function (): void {
    expect(Cache::lock('orders:42', 60)->get())->toBeTrue();
    RateLimiter::hit('login:203.0.113.1', 60);
    deployIdleInsertLock('framework/schedulex-abc', CarbonImmutable::now()->getTimestamp() + 60);

    expect(DB::table('cache_locks')->count())->toBe(2);

    $this->artisan('hirutasu:deploy-idle')->assertExitCode(0);
});

it('cache の頭の _ と % は字のまま比べる（LIKE の当たりにしない）', function (): void {
    config(['cache.prefix' => 'a_b%-']);
    app('cache')->forgetDriver('database');
    DB::table('cache_locks')->insert([
        'key' => 'aXbYZ-framework/schedule-abc',
        'owner' => 'test',
        'expiration' => CarbonImmutable::now()->getTimestamp() + 60,
    ]);

    $this->artisan('hirutasu:deploy-idle')->assertExitCode(0);

    $event = deployIdleEvent('queue:work');
    expect($event->mutex->create($event))->toBeTrue()
        ->and(DB::table('cache_locks')->where('key', 'like', 'a\_b\%-%')->count())->toBe(1);

    $this->artisan('hirutasu:deploy-idle')->assertExitCode(1);
});

it('ロックの表が無ければ 2 を返す（確かめられない）', function (): void {
    config(['cache.stores.database.lock_table' => 'no_such_cache_locks']);
    app('cache')->forgetDriver('database');

    $this->artisan('hirutasu:deploy-idle')
        ->expectsOutputToContain('確かめられません')
        ->doesntExpectOutputToContain('no_such_cache_locks')
        ->assertExitCode(2);
});

it('ロックの DB の接続を作れなければ 2 を返す', function (): void {
    config(['cache.stores.database.lock_connection' => 'no_such_connection']);
    app('cache')->forgetDriver('database');

    $this->artisan('hirutasu:deploy-idle')->assertExitCode(2);
});

it('スケジューラの cache が database でなければ 2 を返す（ロックを数えられない）', function (): void {
    config(['cache.default' => 'array']);

    $this->artisan('hirutasu:deploy-idle')
        ->expectsOutputToContain('database ではありません')
        ->assertExitCode(2);
});

it('メンテナンスの間も動く', function (): void {
    app()->maintenanceMode()->activate([]);

    try {
        expect(app()->isDownForMaintenance())->toBeTrue();

        $this->artisan('hirutasu:deploy-idle')->assertExitCode(0);

        $event = deployIdleEvent('queue:work');
        expect($event->mutex->create($event))->toBeTrue();

        $this->artisan('hirutasu:deploy-idle')->assertExitCode(1);
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});
