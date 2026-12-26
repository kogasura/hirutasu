<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Domain\Audit\ActorType;
use App\Domain\Order\CaptureStatus;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\RefundStatus;
use App\Models\Order;
use App\Models\Scopes\KitchenScope;
use App\Services\Audit\AuditLogger;
use App\Support\Alert;
use App\Support\Database\UnscopedAccess;
use App\Support\StateWrites;
use App\Support\Stripe\Exceptions\AlreadyRefunded;
use App\Support\Stripe\Exceptions\StripeIdempotencyConflict;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\Exceptions\StripeTimedOut;
use App\Support\Stripe\StripeGateway;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 取り消した注文の返金か、仮押さえの解除を Stripe に頼む、ただ 1 つの口（設計書 §12-1・M3 の計画 A-6・PR-9・D-116）。
 * どちらかは注文の capture_status で選ぶ。RELEASING なら解除（下の「解除」）、そうでなければ返金。
 * 取消（RequestRefund のジョブ）・支払いが届いたときの自動の返金・片付けの拾い直し・一括返金が、みな同じこれを呼ぶ。
 * 返金の冪等キーは hirutasu:<APP_ENV>:refund:<注文 ID>、metadata は app・env・order_id（StripeGateway が付ける・A-19）。
 *
 * 呼ぶのはトランザクションの外（Stripe を呼んでいる間に tx を持たない）。渡された注文は古いかもしれないので、
 * 注文の行を引き直してから、次の順に決める:
 * 1. 返金が済んでいる（refund_status=SUCCEEDED）か、もう頼んである（refund_id あり）か、仮押さえを解除済み（RELEASED）なら何もしない。
 *    Webhook の再送で同じ注文に 2 回来ても、頼むのは 1 回だけ（PaymentArrival の CancelAndRefund の注）。
 * 2. CANCELED でなければ何もしない（返金するのは取り消した注文だけ）。
 * 3. payment_intent_id が無ければ頼まず、アラートを出す。
 * 4. Stripe の鍵がそろっていなければ頼まない（依頼し損ねとして、片付けの拾い直しに任せる）。
 * 5. 注文の stripe_account_id が今のアカウントと違えば頼まず、アラートを出す（D-27）。
 * 6. RELEASING なら解除へ回る。そうでなければ返金を頼む。結果は、返金の状態がまだ決まっていない（NULL か PENDING）行にだけ、StateWrites::run の中で書く
 *    （先に届いた Webhook の SUCCEEDED・FAILED を戻さない）。同じ refund_id と状態がもう書いてあれば書かない
 *    （依頼が 2 本重なっても、監査とアラートは 1 回）。failed・canceled なら FAILED にしてアラートを出す（自動ではやり直さない・O-20）。
 *
 * 解除（D-116）: PaymentIntent を取り消す。断られたら PaymentIntent を引き直し、今の状態で決める（断りのコードでは決めない）。
 * - canceled: RELEASED にする（期限が切れて自然に解けた物も同じ）。
 * - succeeded: 実は確定済みだった。CAPTURED・refund_status=PENDING に直し、続けて返金を頼む。
 * - ほか（requires_capture など）・打ち切り・409・引き直しの失敗: RELEASING のまま残し、片付けの拾い直しに任せる。
 * 冪等キーの試行の印は注文の updated_at。解除できなかったら updated_at を進め、頼み直しが前の失敗の返事を受け取らないようにする。
 * どれも RELEASING の行だけを書く（依頼が 2 本重なっても、監査は 1 回）。
 *
 * 頼み損ねても例外を外へ出さない（取消は確定させ、拾い直しに任せる・§12-1）:
 * - 「返金済み」の返事（Stripe の charge_already_refunded＝charge が全額返金済み）は失敗にしない。返金の状態がまだ決まって
 *   いない（NULL か PENDING・refund_id なし）行だけを SUCCEEDED にする（返金の ID は分からないので NULL のまま）。
 *   ダッシュボードで返金した後に取り消した注文は、その返金の refund のイベントが取り消す前に届いていて、もう来ないので、
 *   ここで決めないと PENDING のまま片付けが頼み直し続ける（波 5 の後の決め・2026-11-30 の「返事では決めない」を直した）。
 *   後からその返金が失敗になれば、refund.failed で「返金済みの注文に返金の失敗」のアラートが出る（StripeEventHandler）。
 * - 同じ冪等キーの 409・打ち切り・そのほかの失敗は、状態を変えずに「依頼し損ね」として残す。
 *
 * ログとアラートに出すのは注文 ID と Stripe のコードだけ。PII と決済の ID を出さない。
 */
#[UnscopedAccess(reason: '返金はジョブ・Webhook・定期実行から店の文脈を張らずに呼ばれ、注文の ID で引く（計画 A-4・A-6）')]
final class RefundRequester
{
    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * 注文の返金か解除を頼む。
     *
     * @param  ActorType  $actor  呼んだ側（取消は GUEST・自動の返金は WEBHOOK・拾い直しは CRON・一括返金は OPERATOR）。監査の行に書く（A-16）
     */
    public function request(Order $order, ActorType $actor): void // @phpstan-ignore shipmonk.deadMethod (返金の入口として M3 の計画 A-6 で決めた形。今の呼び手は ID で渡す requestById だけ)
    {
        $this->requestById($order->id, $actor);
    }

    /**
     * 注文 ID で返金か解除を頼む（ジョブは店の文脈を持たないので、モデルでなく ID を運ぶ）。中身は request と同じ。
     */
    public function requestById(int $orderId, ActorType $actor): void
    {
        $order = self::orders()->whereKey($orderId)->first();

        if ($order === null || $order->refund_status === RefundStatus::Succeeded || $order->refund_id !== null
            || $order->capture_status === CaptureStatus::Released) {
            return;
        }

        if ($order->status !== OrderStatus::Canceled) {
            Log::warning('取り消していない注文の返金は頼みません。', ['order_id' => $order->id]);

            return;
        }

        $releasing = $order->capture_status === CaptureStatus::Releasing;
        $what = $releasing ? '仮押さえの解除' : '返金';

        if ($order->payment_intent_id === null) {
            Alert::send(
                "{$what}を頼めません（注文 {$order->id}）",
                "注文 {$order->id} は支払いの ID（payment_intent_id）が無いので、{$what}を頼めませんでした。Stripe のダッシュボードで支払いを確かめ、人の手で{$what}をしてください。",
            );

            return;
        }

        if (! $this->stripe->isConfigured()) {
            Log::warning("Stripe の鍵がそろっていないので、{$what}を頼みませんでした（拾い直しに任せます）。", ['order_id' => $order->id]);

            return;
        }

        if ($this->stripe->accountId() !== $order->stripe_account_id) {
            Alert::send(
                "{$what}を頼めません（注文 {$order->id}）",
                "注文 {$order->id} は今と違う Stripe のアカウントで払われたので、{$what}を頼みませんでした。払われたアカウントのダッシュボードで{$what}をしてください。",
            );

            return;
        }

        if ($releasing) {
            $this->release($order, $order->payment_intent_id, $actor);

            return;
        }

        try {
            $refund = $this->stripe->createRefund($order->id, $order->payment_intent_id);
        } catch (AlreadyRefunded $e) {
            Log::info('Stripe の返事では返金済みでした。返金の状態が決まっていなければ SUCCEEDED にします。', ['order_id' => $order->id, ...$e->context()]);
            $this->recordAlreadyRefunded($order->id, $actor);

            return;
        } catch (StripeIdempotencyConflict $e) {
            Log::warning('同じ冪等キーの返金がまだ処理中でした（依頼し損ねとして拾い直しに任せます）。', ['order_id' => $order->id, ...$e->context()]);

            return;
        } catch (StripeRequestFailed $e) {
            Log::warning('返金を頼めませんでした（依頼し損ねとして拾い直しに任せます）。', [
                'order_id' => $order->id,
                'exception' => $e::class,
                ...$e->context(),
            ]);

            return;
        }

        $status = self::statusOf($refund->status);
        $written = $this->record($order->id, $refund->id, $status, $actor);

        if ($written && $status === RefundStatus::Failed) {
            Alert::send(
                "返金が失敗しました（注文 {$order->id}）",
                "注文 {$order->id} の返金を Stripe が {$refund->status} にしました。自動ではやり直しません。運営者の注文の一覧で確かめ、人の手で返金してください。",
            );
        }
    }

    /**
     * 仮押さえの解除を頼む。確定済みだったと分かったら、返金へ回す。
     */
    private function release(Order $order, string $paymentIntentId, ActorType $actor): void
    {
        $orderId = $order->id;

        try {
            $status = $this->releasedStatus($orderId, $paymentIntentId, $order->updated_at->format('Uu'));
        } catch (StripeRequestFailed $e) {
            Log::warning('仮押さえの解除を頼めませんでした（依頼し損ねとして拾い直しに任せます）。', [
                'order_id' => $orderId,
                'exception' => $e::class,
                ...$e->context(),
            ]);
            $this->renewAttempt($orderId);

            return;
        }

        if ($status === 'canceled') {
            $this->leaveReleasing($orderId, ['capture_status' => CaptureStatus::Released->value], 'order.released', $actor);
        } elseif ($status === 'succeeded') {
            Log::warning('解除を頼んだ支払いは確定済みだったので、返金に回します。', ['order_id' => $orderId]);

            $written = $this->leaveReleasing($orderId, [
                'capture_status' => CaptureStatus::Captured->value,
                'captured_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
                'refund_status' => RefundStatus::Pending->value,
            ], 'order.release_rejected', $actor);

            // 書けなかったなら、重なったもう 1 本が先に書いて返金を頼んでいる
            if ($written) {
                $this->requestById($orderId, $actor);
            }
        } else {
            Log::warning('仮押さえがまだ解けていません（拾い直しに任せます）。', ['order_id' => $orderId, 'intent_status' => $status]);
            $this->renewAttempt($orderId);
        }
    }

    /**
     * 解除できなかった注文の updated_at を進め、次の頼み直しの冪等キー（試行の印）を変える。
     */
    private function renewAttempt(int $orderId): void
    {
        self::releasing($orderId)->update(['updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u')]);
    }

    /**
     * 解除を頼んだ後の PaymentIntent の状態。断られたら引き直した状態を返す。
     *
     * @throws StripeRequestFailed 打ち切り・409・引き直しの失敗（今の状態が分からない）
     */
    private function releasedStatus(int $orderId, string $paymentIntentId, string $attempt): string
    {
        try {
            return $this->stripe->releaseAuthorization($orderId, $paymentIntentId, $attempt)->status;
        } catch (StripeTimedOut|StripeIdempotencyConflict $e) {
            throw $e;
        } catch (StripeRequestFailed $e) {
            Log::info('仮押さえの解除を断られたので、今の状態を引き直します。', ['order_id' => $orderId, ...$e->context()]);

            return $this->stripe->retrievePaymentIntent($paymentIntentId)->status;
        }
    }

    /**
     * 取り消した RELEASING の行だけを書き、書いたら監査を 1 行書く。
     *
     * @param  array<string, string>  $columns
     * @return bool 書いたら true
     */
    private function leaveReleasing(int $orderId, array $columns, string $action, ActorType $actor): bool
    {
        return DB::transaction(function () use ($orderId, $columns, $action, $actor): bool {
            $affected = StateWrites::run(fn (): int => self::releasing($orderId)->update($columns));

            if ($affected !== 1) {
                return false;
            }

            $this->audit->write($actor, null, $action, 'order', $orderId, [
                'detail' => ['captureStatus' => $columns['capture_status']],
            ]);

            return true;
        });
    }

    /**
     * 頼んだ結果を書く。もう SUCCEEDED か FAILED なら書かない。同じ refund_id と状態がもう書いてあっても書かない
     * （update は updated_at も書き換えるので、条件で外さないと影響行数が 1 になる）。書いたら監査を 1 行書く。
     *
     * @return bool 書いたら true
     */
    private function record(int $orderId, string $refundId, RefundStatus $status, ActorType $actor): bool
    {
        return DB::transaction(function () use ($orderId, $refundId, $status, $actor): bool {
            $affected = StateWrites::run(fn (): int => self::orders()
                ->whereKey($orderId)
                ->where(fn (Builder $query): Builder => $query
                    ->whereNull('refund_status')
                    ->orWhere('refund_status', RefundStatus::Pending->value))
                ->whereRaw('NOT (refund_id <=> ? AND refund_status <=> ?)', [$refundId, $status->value])
                ->update(['refund_id' => $refundId, 'refund_status' => $status->value]));

            if ($affected !== 1) {
                return false;
            }

            $this->audit->write($actor, null, 'order.refund_requested', 'order', $orderId, [
                'detail' => ['refundStatus' => $status->value],
            ]);

            return true;
        });
    }

    /**
     * 「返金済み」の返事を受けた。取り消した注文で、返金の状態が決まっていない（NULL か PENDING）・refund_id が無い行だけを
     * SUCCEEDED にする（先に届いた Webhook の状態と返金の ID を書き換えない）。書いたら監査を 1 行書く。
     */
    private function recordAlreadyRefunded(int $orderId, ActorType $actor): void
    {
        DB::transaction(function () use ($orderId, $actor): void {
            $affected = StateWrites::run(fn (): int => self::orders()
                ->whereKey($orderId)
                ->where('status', OrderStatus::Canceled->value)
                ->whereNull('refund_id')
                ->where(fn (Builder $query): Builder => $query
                    ->whereNull('refund_status')
                    ->orWhere('refund_status', RefundStatus::Pending->value))
                ->update(['refund_status' => RefundStatus::Succeeded->value]));

            if ($affected !== 1) {
                return;
            }

            $this->audit->write($actor, null, 'order.refund_requested', 'order', $orderId, [
                'detail' => ['refundStatus' => RefundStatus::Succeeded->value, 'alreadyRefunded' => true],
            ]);
        });
    }

    /**
     * Stripe の返金の状態を、注文の返金の状態にする。知らない値は決めずに PENDING（Webhook が後で決める）。
     */
    private static function statusOf(string $stripeStatus): RefundStatus
    {
        return match ($stripeStatus) {
            'succeeded' => RefundStatus::Succeeded,
            'failed', 'canceled' => RefundStatus::Failed,
            default => RefundStatus::Pending,
        };
    }

    /**
     * 取り消した RELEASING の行。
     *
     * @return Builder<Order>
     */
    private static function releasing(int $orderId): Builder
    {
        return self::orders()
            ->whereKey($orderId)
            ->where('status', OrderStatus::Canceled->value)
            ->where('capture_status', CaptureStatus::Releasing->value);
    }

    /**
     * @return Builder<Order>
     */
    private static function orders(): Builder
    {
        return Order::query()->withoutGlobalScope(KitchenScope::class);
    }
}
