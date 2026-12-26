<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Domain\Audit\ActorType;
use App\Domain\Order\CaptureStatus;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\RefundStatus;
use App\Domain\Time\JstLabel;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Scopes\KitchenScope;
use App\Services\Audit\AuditLogger;
use App\Support\Alert;
use App\Support\Database\UnscopedAccess;
use App\Support\StateWrites;
use App\Support\Stripe\Dto\CheckoutSessionState;
use App\Support\Stripe\Exceptions\CheckoutExpireRejected;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\StripeGateway;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 期限切れの片付けと、返金と仮押さえの解除の拾い直し（設計書 §6-4 S-2・§12-1・D-40・M3 の計画 PR-14）。hirutasu:order-sweep が 1 分ごとに呼ぶ。
 *
 * 期限切れ（status=PENDING・期限〔hold_expires_at〕を過ぎた）:
 * - 決済画面の ID が無い（作成の tx2 の前に落ちた）なら、Stripe を呼ばず EXPIRED にする。
 *   後から払われても、Webhook の EXPIRED→PAID の経路が受ける（PaymentArrival）。
 * - ID があれば、先に決済画面を閉じてから引き直す（閉じる前に見て EXPIRED にすると、その間の支払いが返金になる）。
 *   閉じるのを断られた（もう閉じている・払い終えた・払っている途中）ときは握って、引き直した状態で決める。
 *   - 決済画面が今の鍵から見えない（resource_missing・鍵かアカウントを替えた後の残り）: EXPIRED にする（Atlas と同じ）。
 *     引けないまま残すと、毎分 Stripe を呼んで失敗し続ける。後から払われても、Webhook の EXPIRED→PAID の経路が受ける。
 *     ほかのアカウントや mode（livemode）で払われていても、こちらからは見えないので、EXPIRED にしたら運営にアラートを出して人が見る。
 *     アラートは EXPIRED にした回だけ（影響行数 1 のとき）出す。次の回からは PENDING でないので引かず、同じ注文で繰り返さない。
 *   - 閉じている（expired）: EXPIRED にする。
 *   - 完了（complete）で PaymentIntent がある: PaymentRecorder の経路（日の行 → 注文の行）に渡す。片付けは tx を持たないまま渡す（§12-1）。
 *     金額か通貨が合わずに受けなかった（監査 order.payment_amount_mismatch がある）注文は、次の回から拾わない。
 *     PaymentRecorder がそのとき監査とアラートを 1 回出しており、拾い直すと同じ知らせが出続ける（後は人が決める）。
 *     日が締めてある・店が止められていて取り消して解除か返金を頼んだ注文は、支払い済みと分けて canceled に数える。
 *   - 完了なのに仮押さえが解けている（PaymentIntent が canceled。期限切れ・ダッシュボードでのキャンセル）: EXPIRED にする。
 *     仮押さえには戻らないので、残すと毎分 Stripe を呼び続ける。
 *   - まだ開いている・完了なのに仮押さえも確定もしていない（PaymentRecorder が引き直して決める）: 触らずに残す（次の回がまた見る。最後の受けは Stripe の期限 31 分と expired の Webhook）。
 * - EXPIRED は status=PENDING を条件に書く。日の行をロックしない（§12-1）。PAID に負けた側は影響行数 0 で何もしない。
 *
 * 払われない注文が続いたときの知らせ: 片付けか Webhook が EXPIRED にした注文が、同じ現場 × 店で直近 1 時間に 10 件以上
 * （config の unpaid_alert）になったら、運営にアラートを 1 通出す（1 時間に 1 通まで）。期限切れを片付け終えた後に見る。
 *
 * 返金と解除の拾い直し（CANCELED・refund_id なし・refund_status=PENDING か capture_status=RELEASING・最後の更新から 5 分）:
 * - RefundRequester で頼み直す（取消・自動の返金と同じ 1 つの口・A-6。解除か返金かもそこで選ぶ・D-116）。FAILED は拾わない（O-20）。
 * - 頼めなかった注文（payment_intent_id が無い・今と違う Stripe のアカウントで払われた）は拾い直さない。
 *   RefundRequester がそのときアラートを出しており、拾い直すと同じ知らせが出続ける（ユーザーの決定 2026-11-30）。
 *
 * 期限切れと拾い直しは、それぞれ 50 件ずつを最後の更新の古い順に引く。打ち切りの時刻を過ぎたら次の注文を始めない。
 * 片付かなかった注文は updated_at を進め、次の回の列の後ろへ回す（詰まった 1 件で時間を使い切らない）。
 * 1 件の失敗で全体を止めない（状態を変えずに残し、次の回がまた拾う）。
 * Stripe の鍵がそろっていない間は Stripe を呼ばない（決済画面の ID が無い注文だけを EXPIRED にする・A-10）。
 *
 * 監査（A-16）: EXPIRED に 1 行（CRON）。返金の依頼と PAID の監査は、呼んだ先が CRON で書く。
 * ログとアラートに出すのは注文 ID と Stripe のコード、払われない注文の知らせの現場と店の名前だけ。決済の ID と PII を出さない。
 */
#[UnscopedAccess(reason: '片付けは店の文脈を張らず、全部の店の期限切れの注文と返金の拾い直しを引く（§11-2 の 3・計画 A-4）')]
final class OrderSweeper
{
    /** 1 回に引く件数（期限切れと拾い直しのそれぞれ） */
    private const int BATCH = 50;

    /** 返金と解除の拾い直しは、最後の更新（取消か前の回の後ろ回し）からこれだけ待つ（分）。同じ冪等キーの依頼に重ねない */
    private const int REFUND_RETRY_MINUTES = 5;

    /** DATETIME(6) に書く形 */
    private const string FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly PaymentRecorder $payments,
        private readonly RefundRequester $refunds,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * 片付けを 1 回まわす。
     *
     * @param  CarbonImmutable  $now  今の時刻（PHP で決めて渡す。SQL の NOW() を使わない）
     * @param  CarbonImmutable  $deadline  打ち切りの時刻。過ぎたら次の注文を始めない（始めた注文は途中で止めない）
     * @return array{expired: int, paid: int, canceled: int, left: int, skipped: int, failed: int, refunds: int, aborted: bool}
     */
    public function sweep(CarbonImmutable $now, CarbonImmutable $deadline): array
    {
        $result = ['expired' => 0, 'paid' => 0, 'canceled' => 0, 'left' => 0, 'skipped' => 0, 'failed' => 0, 'refunds' => 0, 'aborted' => false];
        $configured = $this->stripe->isConfigured();
        $unpaid = [];

        foreach ($this->lapsed($now, $configured) as $order) {
            if (self::past($deadline)) {
                $result['aborted'] = true;

                break;
            }

            $settled = $this->settle($order);
            $result[$settled]++;

            if ($settled === 'expired' || $settled === 'skipped') {
                // 同じ現場 × 店は 1 回だけ見る。skipped は、決済画面を閉じた直後の Webhook が先に EXPIRED にした物を含む
                $unpaid["{$order->site_id}:{$order->kitchen_id}"] = $order;
            }

            if ($settled === 'left' || $settled === 'failed') {
                $this->sendToBack($order->id, self::stillLapsed(...));
            }
        }

        foreach ($unpaid as $order) {
            $this->alertUnpaid($order);
        }

        if ($result['aborted'] || ! $configured) {
            return $result;
        }

        foreach ($this->refundsDue($now) as $orderId) {
            if (self::past($deadline)) {
                $result['aborted'] = true;

                return $result;
            }

            $this->retryRefund($orderId);
            $result['refunds']++;
        }

        return $result;
    }

    /**
     * 期限を過ぎた PENDING を、最後の更新の古い順に引く。鍵がそろっていなければ、決済画面の ID が無い物だけ。
     * 金額か通貨が合わずに支払いの経路が受けなかった注文は引かない（拾い直すと、同じ監査とアラートが毎回出る）。
     *
     * @return array<int, Order>
     */
    private function lapsed(CarbonImmutable $now, bool $configured): array
    {
        return self::stillLapsed(self::orders())
            ->where('hold_expires_at', '<=', $now->utc()->format(self::FORMAT))
            ->whereNotExists(fn (QueryBuilder $audit): QueryBuilder => $audit
                ->selectRaw('1')
                ->from('audit_logs')
                ->where('audit_logs.target_type', 'order')
                // target_id は文字列の列。注文 ID を文字にして比べ、(target_type, target_id) の索引に乗せる
                ->whereRaw('audit_logs.target_id = CAST(orders.id AS CHAR)')
                ->where('audit_logs.action', 'order.payment_amount_mismatch'))
            ->when(! $configured, fn (Builder $query): Builder => $query->whereNull('checkout_session_id'))
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get(['id', 'checkout_session_id', 'site_id', 'kitchen_id', 'site_name_snapshot'])
            ->all();
    }

    /**
     * 期限を過ぎた注文 1 件を片付ける。
     *
     * @return 'expired'|'paid'|'canceled'|'left'|'skipped'|'failed' skipped は、引いた後に別の経路（Webhook など）が先に状態を変えていた。
     *                                                               canceled は、届いた支払いを支払いの経路が取り消して解除か返金を頼んだ
     */
    private function settle(Order $order): string
    {
        $sessionId = $order->checkout_session_id;

        try {
            if ($sessionId === null) {
                return $this->expire($order->id, 'none') ? 'expired' : 'skipped';
            }

            $state = $this->closeAndRetrieve($sessionId);

            if ($state === null) {
                Log::warning('期限を過ぎた注文の決済画面が今の Stripe の鍵から見えないので、EXPIRED にします。', ['order_id' => $order->id]);

                if (! $this->expire($order->id, 'missing')) {
                    return 'skipped';
                }

                // EXPIRED にした tx の後で出す（tx の中で積むと、戻したときにアラートごと消える）
                Alert::send(
                    "決済画面が見えない注文を期限切れにしました（注文 {$order->id}）",
                    "注文 {$order->id} は期限を過ぎましたが、決済画面が今の Stripe の鍵から見えないので、期限切れ（EXPIRED）にしました。"
                    .'鍵か Stripe のアカウント・mode（テストと本番）を替えた後の残りなら、注文を作ったときのアカウントと mode のダッシュボードで支払いが無いかを確かめてください。'
                    .'払われていれば、人の手で、仮押さえのキャンセルか返金を決めてください。',
                );

                return 'expired';
            }

            if ($state->status === 'expired') {
                return $this->expire($order->id, 'expired') ? 'expired' : 'skipped';
            }

            $recorded = $state->status === 'complete' && $state->paymentIntentId !== null
                ? $this->payments->record(
                    orderId: $order->id,
                    sessionId: $sessionId,
                    paymentIntentId: $state->paymentIntentId,
                    amountTotal: $state->amountTotal,
                    currency: $state->currency,
                    actor: ActorType::Cron,
                    payer: $state->payer,
                )
                : PaymentRecordResult::NotYet;

            if ($recorded === PaymentRecordResult::Released) {
                return $this->expire($order->id, 'released') ? 'expired' : 'skipped';
            }

            if ($recorded === PaymentRecordResult::Handled) {
                // 支払いの経路が受けなかった（金額の食い違い）なら、PENDING のまま残る。次の回からは lapsed() が引かない。
                // 日が締めてある・店が止められていれば、取り消して解除か返金を頼んでいる（支払い済みと分けて数える）
                return match (self::orders()->whereKey($order->id)->value('status')) {
                    OrderStatus::Paid => 'paid',
                    OrderStatus::Canceled => 'canceled',
                    OrderStatus::Pending => 'left',
                    default => 'skipped',
                };
            }

            Log::info('期限を過ぎた決済画面がまだ閉じていないか、支払いが済んでいないので、次の回にまた見ます。', [
                'order_id' => $order->id,
                'session_status' => $state->status,
                'payment_status' => $state->paymentStatus,
            ]);

            return 'left';
        } catch (StripeRequestFailed $e) {
            Log::warning('期限切れの注文を片付けられませんでした（次の回にまた見ます）。', [
                'order_id' => $order->id,
                'exception' => class_basename($e),
                ...$e->context(),
            ]);

            return 'failed';
        } catch (Throwable $e) {
            report($e);

            return 'failed';
        }
    }

    /**
     * 先に決済画面を閉じてから引き直す。閉じるのを断られた（もう閉じている・払い終えた・払っている途中）ときは握る。
     *
     * @return CheckoutSessionState|null null は、決済画面が今の鍵から見えない（Stripe の resource_missing）
     *
     * @throws StripeRequestFailed
     */
    private function closeAndRetrieve(string $sessionId): ?CheckoutSessionState
    {
        try {
            try {
                $this->stripe->expireCheckoutSession($sessionId);
            } catch (CheckoutExpireRejected) {
                // もう閉じている・払い終えた・払っている途中。引き直した状態で決める
            }

            return $this->stripe->retrieveCheckoutSession($sessionId);
        } catch (StripeRequestFailed $e) {
            if ($e->stripeCode === 'resource_missing') {
                return null;
            }

            throw $e;
        }
    }

    /**
     * PENDING を条件に EXPIRED にし、監査を 1 行書く（CRON）。日の行をロックしない（§12-1）。
     *
     * @param  'none'|'expired'|'missing'|'released'  $session  決済画面の状態（none は ID が無い・missing は今の鍵から見えない・released は完了したが仮押さえが解けている）
     * @return bool EXPIRED にしたら true。先に PAID などに変わっていれば false（影響行数 0）
     */
    private function expire(int $orderId, string $session): bool
    {
        return DB::transaction(function () use ($orderId, $session): bool {
            $affected = StateWrites::run(fn (): int => self::stillLapsed(self::orders()->whereKey($orderId))
                ->update(['status' => OrderStatus::Expired->value]));

            if ($affected !== 1) {
                return false;
            }

            $this->audit->write(ActorType::Cron, null, 'order.expired', 'order', $orderId, [
                'detail' => ['status' => OrderStatus::Expired->value, 'session' => $session],
            ]);

            return true;
        });
    }

    /**
     * 同じ現場 × 店で、払われずに期限切れになった注文が続いていれば、運営に知らせる（しきい値と間は config の unpaid_alert）。
     * 数えるのは監査（order.expired・CRON と WEBHOOK）の時刻。決済画面を作れなかった注文（GUEST）と、後から払われた注文（EXPIRED でなくなった）は数えない。
     * 失敗しても片付けを止めない。
     */
    private function alertUnpaid(Order $order): void
    {
        try {
            $minutes = config()->integer('hirutasu.unpaid_alert.window_minutes');
            $now = CarbonImmutable::now('UTC');

            $count = self::orders()
                ->where('site_id', $order->site_id)
                ->where('kitchen_id', $order->kitchen_id)
                ->where('status', OrderStatus::Expired->value)
                // 監査を時刻の索引で絞ってから注文に当てる（orders には期限切れにした時刻の索引が無い）
                ->whereIn('id', fn (QueryBuilder $audit): QueryBuilder => $audit
                    ->selectRaw('CAST(audit_logs.target_id AS UNSIGNED)')
                    ->from('audit_logs')
                    ->where('audit_logs.created_at', '>', $now->subMinutes($minutes)->format(self::FORMAT))
                    ->where('audit_logs.target_type', 'order')
                    ->where('audit_logs.action', 'order.expired')
                    ->whereIn('audit_logs.actor_type', [ActorType::Cron->value, ActorType::Webhook->value]))
                ->count();

            if ($count < config()->integer('hirutasu.unpaid_alert.count')) {
                return;
            }

            // 名前は印（Cache::add）の前に引く。引けずに落ちたとき、1 通も送らないまま黙らないように（現場の名前は注文の写し）
            $kitchen = Kitchen::query()->withTrashed()->whereKey($order->kitchen_id)->firstOrFail(['id', 'name'])->name;

            if (! Cache::add("order_unpaid_alert:{$order->site_id}:{$order->kitchen_id}", true, $minutes * 60)) {
                return;
            }

            Alert::send(
                "払われない注文が続いています（{$order->site_name_snapshot}・{$kitchen}）",
                "現場「{$order->site_name_snapshot}」の店「{$kitchen}」で、払われずに期限切れになった注文が、直近 {$minutes} 分に {$count} 件ありました（"
                .JstLabel::shortDateTime($now)." の時点）。\n"
                ."1 日の上限を決めた品目は、売り切れに見えることがあります。いたずらが疑わしければ、運営者の画面でこの現場を止めるかを決めてください。\n"
                ."この知らせは、同じ現場と店について {$minutes} 分に 1 通までです。",
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * 返金か解除を頼み直す注文の ID を、最後の更新の古い順に引く。
     * payment_intent_id が無い・今と違うアカウントの注文は引かない（頼めず、アラートが出続けるだけ）。
     *
     * @return array<int, int>
     */
    private function refundsDue(CarbonImmutable $now): array
    {
        return self::stillRefundDue(self::orders())
            ->where('updated_at', '<=', $now->utc()->subMinutes(self::REFUND_RETRY_MINUTES)->format(self::FORMAT))
            ->whereNotNull('payment_intent_id')
            ->where('stripe_account_id', $this->stripe->accountId())
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get(['id'])
            ->map(fn (Order $order): int => $order->id)
            ->all();
    }

    /**
     * 返金か解除を頼み直す。頼めなかった（引いたときの状態のまま）なら、列の後ろへ回す。
     */
    private function retryRefund(int $orderId): void
    {
        try {
            $this->refunds->requestById($orderId, ActorType::Cron);
        } catch (Throwable $e) {
            report($e);
        }

        $this->sendToBack($orderId, self::stillRefundDue(...));
    }

    /**
     * 片付かなかった注文の updated_at を進め、次の回の列の後ろへ回す。引いたときと同じ状態のときだけ。
     * 状態の列に触らないので、監査は書かない。失敗しても次の回は同じ位置から引くだけなので、ログに残して続ける。
     *
     * @param  Closure(Builder<Order>): Builder<Order>  $stillDue  引いたときの条件
     */
    private function sendToBack(int $orderId, Closure $stillDue): void
    {
        try {
            $stillDue(self::orders()->whereKey($orderId))
                ->update(['updated_at' => CarbonImmutable::now('UTC')->format(self::FORMAT)]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * 期限切れとして片付ける注文の状態（引くとき・EXPIRED にするとき・後ろへ回すときで同じ物）。
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private static function stillLapsed(Builder $query): Builder
    {
        return $query->where('status', OrderStatus::Pending->value);
    }

    /**
     * 返金か解除を頼み直す注文の状態（引くときと、後ろへ回すときで同じ物）。
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private static function stillRefundDue(Builder $query): Builder
    {
        return $query
            ->where('status', OrderStatus::Canceled->value)
            ->whereNull('refund_id')
            ->where(fn (Builder $due): Builder => $due
                ->where('refund_status', RefundStatus::Pending->value)
                ->orWhere('capture_status', CaptureStatus::Releasing->value));
    }

    private static function past(CarbonImmutable $deadline): bool
    {
        return CarbonImmutable::now()->greaterThanOrEqualTo($deadline);
    }

    /**
     * @return Builder<Order>
     */
    private static function orders(): Builder
    {
        return Order::query()->withoutGlobalScope(KitchenScope::class);
    }
}
