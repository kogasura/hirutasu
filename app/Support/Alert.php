<?php

declare(strict_types=1);

namespace App\Support;

use App\Mail\AlertMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * 運用アラートを ALERT_EMAIL へ送る（キューに積む）。
 *
 * 決まり:
 * - 件名と本文に PII（呼び名・電話・メール）・IP・鍵・トークンを入れない。
 *   キューの表には暗号にして積むが、ログにはそのまま残る。
 * - アラートが本業を落とさない。送れないときは Log::critical に残し、例外を外へ出さない。
 * - トランザクションの外で呼ぶ。中で呼ぶと、キューの行もその tx に入り、戻したときにアラートごと消える。
 *   中で呼ばれたときは、消えても残るように先に Log::critical にも書く。
 */
final class Alert
{
    public static function send(string $subject, string $body): void
    {
        $to = config('hirutasu.alert_email');

        if (! is_string($to) || $to === '') {
            Log::critical('ALERT_EMAIL が空なので、アラートを送りませんでした。', [
                'subject' => $subject,
                'body' => $body,
            ]);

            return;
        }

        if (DB::transactionLevel() > 0) {
            Log::critical('トランザクションの中でアラートを積みます（戻すと消えます）。', [
                'subject' => $subject,
                'body' => $body,
            ]);
        }

        try {
            Mail::to($to)->queue(new AlertMail($subject, $body));
        } catch (Throwable $e) {
            // 例外の文には SQL や積もうとした中身が入ることがあるので、種類だけを残す。
            Log::critical('アラートをキューに積めませんでした。', [
                'subject' => $subject,
                'body' => $body,
                'exception' => $e::class,
            ]);
        }
    }
}
