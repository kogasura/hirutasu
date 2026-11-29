<?php

declare(strict_types=1);

namespace App\Listeners;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Log;

/**
 * 失敗したジョブ（failed_jobs に入る物）を Log::critical に残す（Queue::failing と同じ）。
 * Laravel が app/Listeners から見つけて登録する。
 *
 * ここではアラートのメールを積まない。アラートのメールが失敗すると、また積んで回り続けるため。
 * failed_jobs の件数を見てアラートを出すのは、心拍の定期実行で行う。
 */
final class LogFailedJob
{
    public function handle(JobFailed $event): void
    {
        // 例外の文には宛先のメールなどが入ることがあるので、種類だけを残す。
        Log::critical('キューのジョブが失敗しました。', [
            'job' => $event->job->resolveName(),
            'uuid' => $event->job->uuid(),
            'connection' => $event->connectionName,
            'exception' => $event->exception::class,
        ]);
    }
}
