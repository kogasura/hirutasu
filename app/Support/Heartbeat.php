<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Database\UnscopedAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 定期実行の心拍（設計書 §9-6）。
 * 定期実行が成功したら beat で時刻を書き、/health が staleNames で古さを見る。
 * 時刻は PHP で決めた UTC。SQL の NOW() は使わない。
 */
#[UnscopedAccess(reason: '心拍の表（cron_heartbeats）を読み書きする。店の持ち物ではない。')]
final class Heartbeat
{
    /** DATETIME(6) に書く形 */
    private const string FORMAT = 'Y-m-d H:i:s.u';

    /**
     * 成功した時刻を書く（行が無ければ作り、あれば時刻を進める）。
     */
    public function beat(string $name): void
    {
        DB::table('cron_heartbeats')->upsert(
            [['name' => $name, 'last_success_at' => CarbonImmutable::now('UTC')->format(self::FORMAT)]],
            ['name'],
            ['last_success_at'],
        );
    }

    /**
     * 古い心拍の名前。行が無いか、最後の成功が線より前の物。
     *
     * @return list<string>
     */
    public function staleNames(?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $lines = self::lines();

        $lastSuccess = DB::table('cron_heartbeats')
            ->whereIn('name', array_keys($lines))
            ->pluck('last_success_at', 'name');

        $stale = [];

        foreach ($lines as $name => $minutes) {
            $last = $lastSuccess->get($name);

            if (! is_string($last) || CarbonImmutable::parse($last, 'UTC')->lt($now->subMinutes($minutes))) {
                $stale[] = $name;
            }
        }

        return $stale;
    }

    /**
     * config の hirutasu.heartbeats（名前 => 線の分）を読む。形が違えば止める。
     *
     * @return array<string, int>
     */
    private static function lines(): array
    {
        $config = config('hirutasu.heartbeats');

        if (! is_array($config)) {
            throw new LogicException('hirutasu.heartbeats の設定がありません。');
        }

        $lines = [];

        foreach ($config as $name => $minutes) {
            if (! is_string($name) || ! is_int($minutes) || $minutes < 1) {
                throw new LogicException('hirutasu.heartbeats の形が違います。名前と、1 以上の分を書いてください。');
            }

            $lines[$name] = $minutes;
        }

        return $lines;
    }
}
