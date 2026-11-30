<?php

declare(strict_types=1);

namespace App\Support\Scheduling;

use App\Support\Database\UnscopedAccess;
use Carbon\CarbonImmutable;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Schedule;

/**
 * スケジューラの重なり止めのロック（withoutOverlapping の mutex）を数える（設計書 §9-4 の 5）。
 * デプロイが「動いているタスクがあるか」を見るのに使う（SSH から ps でプロセスを見られないため）。
 * ロックは、スケジューラが使う cache のストア（database）のロックの表に、
 * Event::mutexName() の名前（framework/schedule-<sha1>）で入る。その頭で始まる行だけを数える。
 * 時刻は PHP で決めて渡す（SQL の NOW() を使わない）。
 */
#[UnscopedAccess(reason: 'スケジューラのロックの表（cache_locks）を数える。店の持ち物ではない。')]
final readonly class ScheduleLocks
{
    public function __construct(private Schedule $schedule) {}

    /**
     * 期限の切れていないスケジュールのロックの数。
     *
     * @param  CarbonImmutable  $now  今の時刻。ロックの期限（UNIX 秒）と比べる
     *
     * @throws ScheduleLocksUnavailable ロックの置き場が DB の cache でないとき
     */
    public function countHeld(CarbonImmutable $now): int
    {
        $events = $this->schedule->events();

        if ($events === []) {
            throw new ScheduleLocksUnavailable('スケジュールがありません。');
        }

        // スケジュールの event は全部、同じ mutex を持つ（Schedule が 1 つ作って渡す）
        $mutex = $events[0]->mutex;

        if (! $mutex instanceof CacheEventMutex) {
            throw new ScheduleLocksUnavailable('スケジューラのロックが cache にありません。');
        }

        $storeName = $mutex->store ?? config('cache.default');

        if (! is_string($storeName) || $storeName === '') {
            throw new ScheduleLocksUnavailable('スケジューラの cache のストアが決まっていません。');
        }

        $store = $mutex->cache->store($storeName)->getStore();

        if (! $store instanceof DatabaseStore) {
            throw new ScheduleLocksUnavailable('スケジューラの cache のストアが database ではありません。');
        }

        // ロックの表の名前は DatabaseStore から読めないので、CacheManager と同じ補いをする
        $table = config("cache.stores.{$storeName}.lock_table") ?? 'cache_locks';

        if (! is_string($table) || $table === '') {
            throw new ScheduleLocksUnavailable('ロックの表の名前が決まっていません。');
        }

        // Event::mutexName() の頭。LIKE の % と _ は字のまま比べる
        $head = $store->getPrefix().'framework'.DIRECTORY_SEPARATOR.'schedule-';

        // DatabaseStore::lock と同じく、ロックの接続が無ければ cache の接続を使う
        return ($store->getLockConnection() ?? $store->getConnection())
            ->table($table)
            ->where('key', 'like', addcslashes($head, '\\%_').'%')
            ->where('expiration', '>', $now->getTimestamp())
            ->count();
    }
}
