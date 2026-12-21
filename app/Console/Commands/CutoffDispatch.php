<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Order\CutoffDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * 締めと発注の知らせ（設計書 §6-4 S-1・§9-6）。1 分ごとに回る。50 秒で打ち切る。
 * 日ごとの失敗（送れなかった・送れる時を過ぎた）は件数とアラートで知らせ、終了コードは成功にする（心拍を止めない）。
 * 全体が落ちたとき（例外）だけ失敗になる。
 */
final class CutoffDispatch extends Command
{
    /** 打ち切りまでの秒。スケジュールのロックの期限（2 分）より短くする（§9-6） */
    private const int DEADLINE_SECONDS = 50;

    protected $signature = 'hirutasu:cutoff';

    protected $description = '締切を過ぎたお弁当の日を締め、店へ発注の知らせを送る';

    public function handle(CutoffDispatcher $dispatcher): int
    {
        $now = CarbonImmutable::now('UTC');
        $result = $dispatcher->run($now, $now->addSeconds(self::DEADLINE_SECONDS));

        $this->info(sprintf(
            '締めた %d 日・送った %d 通・注文が無く送らなかった %d 日・失敗 %d 件・待つ %d 日・送れる時を過ぎた %d 日・送れたか分からない %d 日%s',
            $result['closed'],
            $result['sent'],
            $result['skipped'],
            $result['failed'],
            $result['waiting'],
            $result['tooLate'],
            $result['stale'],
            $result['aborted'] ? '（打ち切りました）' : '',
        ));

        return self::SUCCESS;
    }
}
