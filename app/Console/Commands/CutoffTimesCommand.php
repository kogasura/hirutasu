<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Deploy\CutoffTimes;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * 店の締切の時刻（JST の "HH:MM"）を、重ねずに 1 行ずつ出す（D-67・計画 docs/plan/shop-cutoff.md の C-9）。
 * デプロイ（scripts/deploy/cutoff-times.sh）が SSH で読み、出さない窓（各時刻の前後 30 分）を作る。
 * 出すのは時刻の行だけ。落ちたときは非 0 を返し、時刻の行を出さない。DB は読むだけ。
 */
final class CutoffTimesCommand extends Command
{
    protected $signature = 'hirutasu:cutoff-times';

    protected $description = '店の締切の時刻（JST の HH:MM）を重ねずに 1 行ずつ出す（デプロイの出さない窓を作る）';

    public function handle(): int
    {
        try {
            $times = CutoffTimes::at(CarbonImmutable::now('UTC'));
        } catch (Throwable $e) {
            // 文には SQL や DB の宛先が入りうるので、種類だけ出す
            $this->error('締切の時刻を読めません（'.$e::class.'）。DB に繋がらない見込みです。');

            return self::FAILURE;
        }

        foreach ($times as $time) {
            $this->line($time);
        }

        return self::SUCCESS;
    }
}
