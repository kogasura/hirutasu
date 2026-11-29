<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Kitchen\KitchenSignupPruner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * 期限の切れた登録の行を消す（設計書 §10-3・§9-6）。500 行ずつ・50 秒で打ち切る。
 */
final class PruneKitchenSignups extends Command
{
    /** 打ち切りまでの秒。スケジュールのロックの期限（10 分）より短くする */
    private const int DEADLINE_SECONDS = 50;

    protected $signature = 'hirutasu:kitchen-signups-prune';

    protected $description = '期限から 1 日を過ぎた登録の行を消す';

    public function handle(KitchenSignupPruner $pruner): int
    {
        $deadline = microtime(true) + self::DEADLINE_SECONDS;
        $deleted = $pruner->prune(CarbonImmutable::now('UTC'), $deadline);

        $this->info("期限の切れた登録の行を {$deleted} 行消しました。");

        return self::SUCCESS;
    }
}
