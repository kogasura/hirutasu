<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Domain\Audit\ActorType;
use App\Domain\Order\CaptureStatus;
use App\Domain\Order\OrderStatus;
use App\Domain\ServiceDay\ServiceDayStatus;
use App\Models\Order;
use App\Models\Scopes\KitchenScope;
use App\Services\Audit\AuditLogger;
use App\Support\Alert;
use App\Support\Database\UnscopedAccess;
use App\Support\StateWrites;
use App\Support\Stripe\Exceptions\StripeIdempotencyConflict;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\Exceptions\StripeTimedOut;
use App\Support\Stripe\StripeGateway;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 締めた日の注文の代金を確定する（仮押さえのキャプチャ・D-116）。hirutasu:capture が 1 分ごとに呼ぶ。
 *
 * 拾うのは、PAID・AUTHORIZED で、お弁当の日が CLOSED か DISPATCHED の注文だけ。日が OPEN の間は確定しない
 * （締まらなかった日は店に発注が行っていないので、仮押さえが期限で解けるのを待つ）。
 * 注文者の取り消しは日が OPEN の間だけなので、確定とは重ならない。それでも書くときは今の状態を条件にする。
 *
 * 1 件ずつ、トランザクションの外で Stripe に確定を頼む。断られたら PaymentIntent を引き直し、今の状態で決める（断りのコードでは決めない）。
 * - succeeded: CAPTURED にする。
 * - canceled（期限切れなど）: CAPTURE_FAILED にして、運営にアラートを出す。注文は PAID のまま（店は作る・ユーザーの決定）。
 * - ほか（requires_capture など）・打ち切り・409・引き直しの失敗: AUTHORIZED のまま updated_at だけを進め、列の後ろへ回す。
 *
 * 冪等キーの試行の印は注文の updated_at。確定できなければ進むので、頼み直しが前の失敗の返事を受け取らない。
 *
 * 今と違う Stripe のアカウントで払われた注文は頼まず、まとめてアラートを出す（1 日に 1 通まで）。
 * 締切から 30 分を過ぎても確定を待っている注文（アカウント・決済の ID・Stripe の鍵の有無によらない）も、確定を回した後にまとめてアラートを出す（1 日に 1 通まで）。
 * 1 件の失敗で全体を止めない。ログとアラートに出すのは注文 ID と Stripe のコードだけ。決済の ID と PII を出さない。
 */
#[UnscopedAccess(reason: '確定は店の文脈を張らず、全部の店の締めた日の注文を引く（定期実行・D-116）')]
final class OrderCapturer
{
    /** 1 回に引く件数 */
    private const int BATCH = 50;

    /** まとめて出す知らせ（別のアカウント・長く残った注文）の、それぞれの間（秒） */
    private const int ALERT_SECONDS = 86400;

    /** 締切からこれだけ過ぎても確定を待っている注文を知らせる（分） */
    private const int STUCK_MINUTES = 30;

    /** DATETIME(6) に書く形 */
    private const string FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * 確定を 1 回まわす。
     *
     * @param  CarbonImmutable  $deadline  打ち切りの時刻。過ぎたら次の注文を始めない（始めた注文は途中で止めない）
     * @return array{captured: int, failed: int, left: int, skipped: int, aborted: bool} skipped は、引いた後に別の経路が先に状態を変えていた
     */
    public function run(CarbonImmutable $deadline): array
    {
        $result = $this->captureDue($deadline);
        $this->alertStuck();

        return $result;
    }

    /**
     * @return array{captured: int, failed: int, left: int, skipped: int, aborted: bool}
     */
    private function captureDue(CarbonImmutable $deadline): array
    {
        $result = ['captured' => 0, 'failed' => 0, 'left' => 0, 'skipped' => 0, 'aborted' => false];

        if (! $this->stripe->isConfigured()) {
            return $result;
        }

        $account = $this->stripe->accountId();
        $this->alertOtherAccounts($account);

        $orders = self::due()
            ->where('stripe_account_id', $account)
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get(['id', 'payment_intent_id', 'updated_at']);

        foreach ($orders as $order) {
            if (CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                $result['aborted'] = true;

                break;
            }

            $result[$this->capture($order->id, (string) $order->payment_intent_id, $order->updated_at->format('Uu'))]++;
        }

        return $result;
    }

    /**
     * @return 'captured'|'failed'|'left'|'skipped'
     */
    private function capture(int $orderId, string $paymentIntentId, string $attempt): string
    {
        try {
            $status = $this->statusAfterCapture($orderId, $paymentIntentId, $attempt);

            if ($status === 'succeeded') {
                return $this->leaveAuthorized($orderId, [
                    'capture_status' => CaptureStatus::Captured->value,
                    'captured_at' => CarbonImmutable::now('UTC')->format(self::FORMAT),
                ], 'order.captured') ? 'captured' : 'skipped';
            }

            if ($status === 'canceled') {
                if (! $this->leaveAuthorized($orderId, ['capture_status' => CaptureStatus::CaptureFailed->value], 'order.capture_failed')) {
                    return 'skipped';
                }

                Alert::send(
                    "代金を確定できませんでした（注文 {$orderId}）",
                    "注文 {$orderId} は、カードの仮押さえが解けていて代金を確定できませんでした。自動ではやり直しません。"
                    .'注文は受けたままで、店はお弁当を作ります。Stripe のダッシュボードで支払いを確かめ、代金をどうするかを決めてください。',
                );

                return 'failed';
            }

            Log::warning('代金をまだ確定できていません（次の回にまた頼みます）。', ['order_id' => $orderId, 'intent_status' => $status]);
        } catch (StripeRequestFailed $e) {
            Log::warning('代金の確定を頼めませんでした（次の回にまた頼みます）。', [
                'order_id' => $orderId,
                'exception' => class_basename($e),
                ...$e->context(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        $this->sendToBack($orderId);

        return 'left';
    }

    /**
     * 確定を頼んだ後の PaymentIntent の状態。断られたら引き直した状態を返す。
     *
     * @throws StripeRequestFailed 打ち切り・409・引き直しの失敗（今の状態が分からない）
     */
    private function statusAfterCapture(int $orderId, string $paymentIntentId, string $attempt): string
    {
        try {
            return $this->stripe->capturePayment($orderId, $paymentIntentId, $attempt)->status;
        } catch (StripeTimedOut|StripeIdempotencyConflict $e) {
            throw $e;
        } catch (StripeRequestFailed $e) {
            Log::info('代金の確定を断られたので、今の状態を引き直します。', ['order_id' => $orderId, ...$e->context()]);

            return $this->stripe->retrievePaymentIntent($paymentIntentId)->status;
        }
    }

    /**
     * PAID で AUTHORIZED の行だけを書き、書いたら監査を 1 行書く。
     *
     * @param  array<string, string>  $columns
     * @return bool 書いたら true
     */
    private function leaveAuthorized(int $orderId, array $columns, string $action): bool
    {
        return DB::transaction(function () use ($orderId, $columns, $action): bool {
            $affected = StateWrites::run(fn (): int => self::authorized()->whereKey($orderId)->update($columns));

            if ($affected !== 1) {
                return false;
            }

            $this->audit->write(ActorType::Cron, null, $action, 'order', $orderId, [
                'detail' => ['captureStatus' => $columns['capture_status']],
            ]);

            return true;
        });
    }

    /**
     * 確定できなかった注文の updated_at を進め、次の回の列の後ろへ回す。失敗しても次の回は同じ位置から引くだけ。
     */
    private function sendToBack(int $orderId): void
    {
        try {
            self::authorized()->whereKey($orderId)->update(['updated_at' => CarbonImmutable::now('UTC')->format(self::FORMAT)]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * 今と違う Stripe のアカウントで払われた、確定を待つ注文を運営に知らせる。失敗しても確定を止めない。
     */
    private function alertOtherAccounts(string $account): void
    {
        try {
            $ids = self::due()->where('stripe_account_id', '!=', $account)->orderBy('id')->limit(self::BATCH)->pluck('id');

            if ($ids->isEmpty() || ! Cache::add('order_capture_account_alert', true, self::ALERT_SECONDS)) {
                return;
            }

            Alert::send(
                '代金を確定できない注文があります（別の Stripe のアカウント）',
                "次の注文は今と違う Stripe のアカウントで払われたので、代金の確定を頼みませんでした。払われたアカウントのダッシュボードで、仮押さえの期限までに確定してください。\n"
                .'注文 '.$ids->implode('・')."\n"
                .'この知らせは 1 日に 1 通まで、'.self::BATCH.' 件までです。',
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * 締めたのに確定を待ったままの注文を運営に知らせる。締めた時刻の列は無いので、締切（cutoff_at）から数える。失敗しても確定を止めない。
     */
    private function alertStuck(): void
    {
        try {
            $ids = self::waiting(CarbonImmutable::now('UTC')->subMinutes(self::STUCK_MINUTES))->orderBy('id')->limit(self::BATCH)->pluck('id');

            if ($ids->isEmpty() || ! Cache::add('order_capture_stuck_alert', true, self::ALERT_SECONDS)) {
                return;
            }

            Alert::send(
                '代金の確定が終わっていない注文があります',
                '次の注文は、受付の締切から '.self::STUCK_MINUTES." 分を過ぎても代金を確定できていません。Stripe のダッシュボードで支払いを確かめ、仮押さえの期限までに確定してください。\n"
                .'注文 '.$ids->implode('・')."\n"
                .'この知らせは 1 日に 1 通まで、'.self::BATCH.' 件までです。',
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * 確定を頼む注文（アカウントは見ない）。
     *
     * @return Builder<Order>
     */
    private static function due(): Builder
    {
        return self::waiting()->whereNotNull('payment_intent_id');
    }

    /**
     * 締めた日の、確定を待つ注文。
     *
     * @param  CarbonImmutable|null  $cutoffBefore  渡せば、締切がこれより前の日だけ
     * @return Builder<Order>
     */
    private static function waiting(?CarbonImmutable $cutoffBefore = null): Builder
    {
        return self::authorized()
            ->whereIn('service_day_id', fn (QueryBuilder $days): QueryBuilder => $days
                ->select('id')
                ->from('service_days')
                ->whereIn('status', [ServiceDayStatus::Closed->value, ServiceDayStatus::Dispatched->value])
                ->when($cutoffBefore !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('cutoff_at', '<', $cutoffBefore?->format(self::FORMAT))));
    }

    /**
     * @return Builder<Order>
     */
    private static function authorized(): Builder
    {
        return Order::query()->withoutGlobalScope(KitchenScope::class)
            ->where('status', OrderStatus::Paid->value)
            ->where('capture_status', CaptureStatus::Authorized->value);
    }
}
