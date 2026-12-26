<?php

declare(strict_types=1);

use App\Support\Heartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| 定期実行（設計書 §9-6）。cron が cron/schedule.sh で 1 分ごとに schedule:run を呼ぶ。
| スケジューラは同じ時刻のタスクを定義の順に 1 つずつ動かす。
| 締め（hirutasu:cutoff）は、queue:work と片付け（hirutasu:order-sweep）より後に定義する。
| メンテナンスの間は動かさない（evenInMaintenanceMode を付けない）。
| withoutOverlapping のロックの期限は間隔より短くする（既定の 24 時間だと、止まったときに丸 1 日飛ぶ）。
| withoutOverlapping は全部のスケジュールに付ける。デプロイはこのロックで動いているタスクを見る
| （hirutasu:deploy-idle・tests/Guard/ScheduleOverlapTest.php）。
*/

// メールの送り出しと一括返金の依頼。外に出して、ほかのタスクを待たせない
Schedule::command('queue:work --stop-when-empty --max-time=50')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping(2)
    ->onSuccess(function (Heartbeat $heartbeat): void {
        $heartbeat->beat('queue-work');
    });

// 期限切れの片付けと返金の拾い直し（S-2・D-40）。決済画面の期限 10 分をこちらから閉じるので毎分。
// 外に出して、ほかのタスク（締め）を待たせない。50 秒で打ち切る（ロックの 2 分より短く）
Schedule::command('hirutasu:order-sweep')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping(2)
    ->onSuccess(function (Heartbeat $heartbeat): void {
        $heartbeat->beat('order-sweep');
    });

// 締めと発注の知らせ（S-1）。締切を過ぎて注文が確定した日を、遅れ 1 分以内で締めて送るので毎分。
// 外に出して、ほかのタスクを待たせない。50 秒で打ち切る（ロックの 2 分より短く）。日ごとの失敗では心拍を止めない
Schedule::command('hirutasu:cutoff')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping(2)
    ->onSuccess(function (Heartbeat $heartbeat): void {
        $heartbeat->beat('cutoff');
    });

// 締めた日の注文の代金の確定（D-116）。締めの後に定義する。
// 外に出して、ほかのタスクを待たせない。50 秒で打ち切る（ロックの 2 分より短く）。1 件ごとの失敗では心拍を止めない
Schedule::command('hirutasu:capture')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping(2)
    ->onSuccess(function (Heartbeat $heartbeat): void {
        $heartbeat->beat('capture');
    });

// 失敗したジョブを 30 日で片付ける（設計書 §10-5）
Schedule::command('queue:prune-failed --hours=720')
    ->dailyAt('04:30')
    ->timezone('Asia/Tokyo')
    ->withoutOverlapping(10);

// 期限の切れた cache の行を消す。database の cache は、同じキーを読んだときにしか期限切れの行を消さない
// （レート制限のバケットが IP やトークンごとに残り続ける）。1,000 行ずつ・50 秒で打ち切る。
Artisan::command('hirutasu:cache-prune', function (): void {
    $deadline = microtime(true) + 50;
    $now = time();
    $deleted = 0;

    // lock_table の既定は null で、Laravel は cache_locks で補う（CacheManager）。同じ補いをする
    $tables = [config('cache.stores.database.table') ?? 'cache', config('cache.stores.database.lock_table') ?? 'cache_locks'];

    foreach ($tables as $table) {
        if (! is_string($table) || $table === '') {
            continue;
        }

        do {
            $count = DB::table($table)->where('expiration', '<=', $now)->limit(1000)->delete();
            $deleted += $count;
        } while ($count > 0 && microtime(true) < $deadline);
    }

    $this->info("期限の切れた cache の行を {$deleted} 行消しました。");
})->purpose('期限の切れた database の cache の行を消す');

// 外に出して、毎時 0 分のほかのタスク（締め）を待たせない
Schedule::command('hirutasu:cache-prune')
    ->hourly()
    ->runInBackground()
    ->withoutOverlapping(10);

// 期限から 1 日を過ぎた登録の行を消す（設計書 §10-3）。50 秒で打ち切る。
// 心拍は付けない。監査も書かない（PII の行の片付けで、件数を残すかは §10-5 の記録の整理と合わせて後で決める）。
Schedule::command('hirutasu:kitchen-signups-prune')
    ->dailyAt('04:40')
    ->timezone('Asia/Tokyo')
    ->runInBackground()
    ->withoutOverlapping(10);
