<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Scheduling\ScheduleLocks;
use App\Support\Scheduling\ScheduleLocksUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * 動いているスケジュールのタスクが無いかを、終了コードで返す（設計書 §9-4 の 5）。
 * デプロイ（scripts/deploy/deploy.sh）が、メンテナンスの間に今の版の artisan で呼んで待つ。
 * 0: 無い。1: ある（期限の切れていないロックがある）。2: 確かめられない（DB に繋がらない・表が無いなど）。
 * キーの名前は出さず、数だけ出す。
 */
final class DeployIdle extends Command
{
    /** 確かめられないときの終了コード（1 は「動いている」） */
    public const int UNKNOWN = 2;

    protected $signature = 'hirutasu:deploy-idle';

    protected $description = '動いているスケジュールのタスクが無いかを、終了コードで返す（0 無い・1 ある・2 確かめられない）';

    public function handle(ScheduleLocks $locks): int
    {
        try {
            $held = $locks->countHeld(CarbonImmutable::now('UTC'));
        } catch (ScheduleLocksUnavailable $e) {
            $this->error("確かめられません: {$e->getMessage()}");

            return self::UNKNOWN;
        } catch (Throwable $e) {
            // 文には SQL やキーの名前が入りうるので、種類だけ出す
            $this->error('確かめられません（'.$e::class.'）。DB に繋がらないか、ロックの表が無い見込みです。');

            return self::UNKNOWN;
        }

        if ($held > 0) {
            $this->line("動いているタスクのロック: {$held} 個");

            return self::FAILURE;
        }

        $this->line('動いているタスクのロック: 0 個');

        return self::SUCCESS;
    }
}
