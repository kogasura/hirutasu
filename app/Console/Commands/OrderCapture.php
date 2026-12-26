<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Order\OrderCapturer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * 締めた日の注文の代金の確定（D-116）。1 分ごとに回る。50 秒で打ち切る。
 * 1 件ごとの失敗は件数とアラートで知らせ、終了コードは成功にする（心拍を止めない）。
 */
final class OrderCapture extends Command
{
    /** 打ち切りまでの秒。スケジュールのロックの期限（2 分）より短くする（§9-6） */
    private const int DEADLINE_SECONDS = 50;

    protected $signature = 'hirutasu:capture';

    protected $description = '締めた日の注文の代金を確定する';

    public function handle(OrderCapturer $capturer): int
    {
        $result = $capturer->run(CarbonImmutable::now('UTC')->addSeconds(self::DEADLINE_SECONDS));

        $this->info(sprintf(
            '確定 %d 件・確定できず %d 件・次の回へ %d 件・先に変わっていた %d 件%s',
            $result['captured'],
            $result['failed'],
            $result['left'],
            $result['skipped'],
            $result['aborted'] ? '（打ち切りました）' : '',
        ));

        return self::SUCCESS;
    }
}
