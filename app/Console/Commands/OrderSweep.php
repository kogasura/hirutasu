<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Order\OrderSweeper;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * 期限切れの片付けと、返金と仮押さえの解除の拾い直し（設計書 §6-4 S-2・§9-6・D-40）。1 分ごとに回る。50 秒で打ち切る。
 */
final class OrderSweep extends Command
{
    /** 打ち切りまでの秒。スケジュールのロックの期限（2 分）より短くする（§9-6） */
    private const int DEADLINE_SECONDS = 50;

    protected $signature = 'hirutasu:order-sweep';

    protected $description = '期限を過ぎた注文を片付け、依頼し損ねた返金と解除を頼み直す';

    public function handle(OrderSweeper $sweeper): int
    {
        $now = CarbonImmutable::now('UTC');
        $result = $sweeper->sweep($now, $now->addSeconds(self::DEADLINE_SECONDS));

        $this->info(sprintf(
            '期限切れ %d 件・支払い済み %d 件・取り消し %d 件・残した %d 件・先に変わっていた %d 件・失敗 %d 件・返金と解除の頼み直し %d 件%s',
            $result['expired'],
            $result['paid'],
            $result['canceled'],
            $result['left'],
            $result['skipped'],
            $result['failed'],
            $result['refunds'],
            $result['aborted'] ? '（打ち切りました）' : '',
        ));

        return self::SUCCESS;
    }
}
