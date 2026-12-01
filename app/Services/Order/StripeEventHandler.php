<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Domain\Audit\ActorType;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\RefundStatus;
use App\Models\Order;
use App\Models\Scopes\KitchenScope;
use App\Services\Audit\AuditLogger;
use App\Support\Alert;
use App\Support\Database\UnscopedAccess;
use App\Support\StateWrites;
use App\Support\Stripe\Dto\WebhookEvent;
use App\Support\Stripe\StripeGateway;
use Illuminate\Container\Attributes\Config;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 署名を確かめた Stripe のイベントを、種類ごとに振り分ける（設計書 §12-1・M3 の計画 PR-11a・PR-11b）。扱うのは 7 つ:
 * - 支払いが届いた 2 つ（checkout.session.completed・checkout.session.async_payment_succeeded）: PaymentRecorder に渡す。
 * - 決済画面の期限切れ（checkout.session.expired）: PENDING の注文だけを EXPIRED にする。
 * - 返金の 4 つ（refund.created・refund.updated・refund.failed・charge.refunded）: 注文の refund_status を決める。
 *   返金の状態を決めるのはこのイベントだけ（RefundRequester の「返金済み」の返事では決めない・2026-11-30 の決め）。
 * ほかの種類は何もしない。
 *
 * 扱う前に、この app とこの環境の注文かを見る（M3 の計画 A-20）。次のどれかなら何もしない（呼ぶ側は 200 を返す）:
 * - livemode が今の鍵と違う（設計書 §9-10・§12）。
 * - metadata の app が StripeGateway::APP でない・env が今の APP_ENV でない（手元と公開前の本番が同じテストのアカウントを使う・A-19）。
 *   charge.refunded は metadata を持たない（決済画面の metadata は charge に写らない）ので、ここは見ず、下の ID の一致だけで決める。
 *   PaymentIntent は自分の決済画面から生まれた物なので、別の環境の注文の行が同じ ID を持つことは無い。
 * - 決済画面・期限切れ: 注文 ID・決済画面の ID が無い。支払い: payment_status が paid でない。
 * - 決済の ID（決済画面・PaymentIntent・返金）が注文の行と違う（行がまだ持っていなければ通し、同じ tx で書く）。
 *
 * 期限切れと返金は注文の行だけを書き、お弁当の日の行を取りにいかない（握ると順が逆になる・§12-1）。
 * tx の外で注文を引き、tx の中は注文の行の FOR UPDATE から始める。状態の列は StateWrites::run の中で書く。
 *
 * 返金の状態の決め方（設計書 §5-3・§12-1）:
 * - 書くのは取り消した（CANCELED）注文だけ。昼タスが返金を頼むのは CANCELED の注文だけ（RefundRequester）なので、
 *   ほかの状態の注文に届いた返金（ダッシュボードの手の返金など）は状態を変えず、warning だけ残す。
 * - 部分返金（返金の額が注文の額に足りない）では状態を変えない。
 * - SUCCEEDED と FAILED は終わりの状態で、ほかへ動かさない（通知は前後しうる。SUCCEEDED を戻さない・
 *   後から届いた pending や charge.refunded で失敗を消さない）。決めてよいのは、状態が無いか PENDING の注文だけ。
 * - 新しく FAILED になったら、tx の後にアラートを出す（自動ではやり直さない・O-20）。
 * - SUCCEEDED の注文に失敗（refund.* の failed・canceled）が届いたら、状態は戻さず、warning と tx の後のアラートを出す。
 *   charge.refunded は返金が pending の間にも届きうるので、SUCCEEDED の後の失敗を黙って捨てない。
 *   状態を残さないので、同じ失敗の通知の再送ではアラートがもう 1 回出る。
 *
 * 監査（A-16）: 期限切れ（order.expired）と返金の状態の変化（order.refund_updated）に 1 行ずつ、actor は WEBHOOK。
 * metadata に PII と決済の ID を書かない。
 * ログには種類と理由だけを出す。注文 ID・決済の ID・customer_details（メールなど）を出さない。
 */
#[UnscopedAccess(reason: 'Webhook は店の文脈を張らず、注文 ID・返金の ID・PaymentIntent で注文の行を引く（§11-2 の 3・計画 A-4）')]
final class StripeEventHandler
{
    /** 支払いが届いたイベント */
    private const array PAID_EVENTS = ['checkout.session.completed', 'checkout.session.async_payment_succeeded'];

    /** 決済画面の期限が切れたイベント */
    private const string EXPIRED_EVENT = 'checkout.session.expired';

    /** 返金のイベント（metadata に app・env・order_id を持つ） */
    private const array REFUND_EVENTS = ['refund.created', 'refund.updated', 'refund.failed'];

    /** 返金で charge が変わったイベント（metadata を持たない・返金が成り立った） */
    private const string CHARGE_REFUNDED_EVENT = 'charge.refunded';

    /** applyRefund の返り: 新しく FAILED にした */
    private const string ALERT_FAILED = 'failed';

    /** applyRefund の返り: SUCCEEDED の注文に失敗が届いた（状態は変えない） */
    private const string ALERT_FAILED_AFTER_SUCCEEDED = 'failed_after_succeeded';

    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly PaymentRecorder $recorder,
        private readonly AuditLogger $audit,
        #[Config('app.env')] private readonly string $environment,
    ) {}

    public function handle(WebhookEvent $event): void
    {
        if (in_array($event->type, self::PAID_EVENTS, true)) {
            $this->paymentArrived($event);
        } elseif ($event->type === self::EXPIRED_EVENT) {
            $this->checkoutExpired($event);
        } elseif (in_array($event->type, self::REFUND_EVENTS, true) || $event->type === self::CHARGE_REFUNDED_EVENT) {
            $this->refundChanged($event);
        }
    }

    private function paymentArrived(WebhookEvent $event): void
    {
        $reason = $this->foreignReason($event)
            ?? ($event->paymentStatus !== 'paid' ? '支払いが済んでいない' : null);

        if ($reason !== null || $event->orderId === null || $event->sessionId === null) {
            self::skipped($event, $reason ?? '注文 ID か決済画面の ID が無い');

            return;
        }

        $this->recorder->record(
            orderId: $event->orderId,
            sessionId: $event->sessionId,
            paymentIntentId: $event->paymentIntentId,
            amountTotal: $event->amountTotal,
            currency: $event->currency,
            actor: ActorType::Webhook,
        );
    }

    /**
     * 決済画面の期限が切れた。PENDING の注文だけを EXPIRED にする（PAID・CANCELED・EXPIRED は触らない。再送でも結果は同じ）。
     */
    private function checkoutExpired(WebhookEvent $event): void
    {
        $reason = $this->foreignReason($event);

        if ($reason !== null || $event->orderId === null || $event->sessionId === null) {
            self::skipped($event, $reason ?? '注文 ID か決済画面の ID が無い');

            return;
        }

        $orderId = $event->orderId;
        $sessionId = $event->sessionId;

        // 注文の行だけを握る（お弁当の日の行は取りにいかない）
        $found = DB::transaction(function () use ($event, $orderId, $sessionId): bool {
            $order = self::orders()->whereKey($orderId)->lockForUpdate()->first();

            if ($order === null) {
                return false;
            }

            if (! self::matchesWhenKnown($order->checkout_session_id, $sessionId)
                || ! self::matchesWhenKnown($order->payment_intent_id, $event->paymentIntentId)) {
                Log::warning('期限が切れた決済画面か PaymentIntent が注文と違うので、扱いませんでした。');

                return true;
            }

            if ($order->status !== OrderStatus::Pending) {
                return true;
            }

            StateWrites::run(fn (): bool => $order->forceFill([
                'status' => OrderStatus::Expired,
                'checkout_session_id' => $sessionId,
            ])->save());

            $this->audit->write(ActorType::Webhook, null, 'order.expired', 'order', $order->id, [
                'detail' => ['from' => OrderStatus::Pending->value],
            ]);

            return true;
        });

        if (! $found) {
            self::skipped($event, '注文が見つからない');
        }
    }

    /**
     * 返金の状態が変わった。返金の ID か PaymentIntent で注文を引き、取り消した注文の refund_status を決める。
     */
    private function refundChanged(WebhookEvent $event): void
    {
        $reason = $this->foreignReason($event);

        if ($reason !== null || ($event->refundId === null && $event->paymentIntentId === null)) {
            self::skipped($event, $reason ?? '返金の ID も PaymentIntent も無い');

            return;
        }

        // tx の外で、返金の ID で引き、知らなければ PaymentIntent で引く（返金の ID を書く前に届いた通知・「返金済み」の返事の後）
        $order = ($event->refundId !== null ? self::orders()->where('refund_id', $event->refundId)->first(['id']) : null)
            ?? ($event->paymentIntentId !== null ? self::orders()->where('payment_intent_id', $event->paymentIntentId)->first(['id']) : null);

        if ($order === null) {
            self::skipped($event, '注文が見つからない');

            return;
        }

        $orderId = $order->id;
        $alert = DB::transaction(fn (): ?string => $this->applyRefund($orderId, $event));

        if ($alert === self::ALERT_FAILED) {
            Alert::send(
                "返金が失敗しました（注文 {$orderId}）",
                "注文 {$orderId} の返金を Stripe が失敗にしました。自動ではやり直しません。運営者の注文の一覧で確かめ、人の手で返金してください。",
            );
        } elseif ($alert === self::ALERT_FAILED_AFTER_SUCCEEDED) {
            Alert::send(
                "返金済みの注文に返金の失敗が届きました（注文 {$orderId}）",
                "注文 {$orderId} は返金済み（SUCCEEDED）ですが、後から Stripe が返金を失敗にしました。注文の状態は変えていません。Stripe のダッシュボードで返金を確かめ、届いていなければ人の手で返金してください。",
            );
        }
    }

    /**
     * 注文の行を握って、返金の状態を書く。
     *
     * @return self::ALERT_*|null tx の後に出すアラートの種類（出さなければ null）
     */
    private function applyRefund(int $orderId, WebhookEvent $event): ?string
    {
        $order = self::orders()->whereKey($orderId)->lockForUpdate()->first();

        if ($order === null) {
            return null;
        }

        if (($event->orderId !== null && $event->orderId !== $order->id)
            || ! self::matchesWhenKnown($order->refund_id, $event->refundId)
            || ! self::matchesWhenKnown($order->payment_intent_id, $event->paymentIntentId)) {
            Log::warning('届いた返金の注文 ID・返金の ID・PaymentIntent が注文と違うので、扱いませんでした。');

            return null;
        }

        if ($order->status !== OrderStatus::Canceled) {
            Log::warning('取り消していない注文に返金の通知が届いたので、状態を変えませんでした。', ['type' => $event->type]);

            return null;
        }

        if ($event->amount === null || $event->amount < $order->amount) {
            Log::warning('部分返金（または額の無い返金）の通知なので、返金の状態を変えませんでした。', ['type' => $event->type]);

            return null;
        }

        $from = $order->refund_status;
        $to = self::refundStatusOf($event);

        if (! self::canMove($from, $to)) {
            if ($from === RefundStatus::Succeeded && $to === RefundStatus::Failed) {
                Log::warning('返金済みの注文に返金の失敗が届いたので、状態を変えずにアラートを出します。', ['type' => $event->type]);

                return self::ALERT_FAILED_AFTER_SUCCEEDED;
            }

            return null;
        }

        $order->forceFill([
            'refund_status' => $to,
            'refund_id' => $order->refund_id ?? $event->refundId,
            'payment_intent_id' => $order->payment_intent_id ?? $event->paymentIntentId,
        ]);

        // 状態も返金の ID も変わらない再送は、書かず監査も残さない
        if (! $order->isDirty()) {
            return null;
        }

        StateWrites::run(fn (): bool => $order->save());

        $this->audit->write(ActorType::Webhook, null, 'order.refund_updated', 'order', $order->id, [
            'detail' => ['event' => $event->type, 'from' => $from?->value, 'refundStatus' => $to->value],
        ]);

        return $to === RefundStatus::Failed && $from !== RefundStatus::Failed ? self::ALERT_FAILED : null;
    }

    /**
     * イベントが、この app とこの環境の物か。違えば理由を返す（A-20）。
     * charge.refunded は metadata を持たないので、app と env は見ない（livemode だけを見る）。
     */
    private function foreignReason(WebhookEvent $event): ?string
    {
        return match (true) {
            $event->livemode !== $this->stripe->livemode() => 'livemode が今の鍵と違う',
            $event->type === self::CHARGE_REFUNDED_EVENT => null,
            $event->app !== StripeGateway::APP => 'app の印が違う',
            $event->env !== $this->environment => 'env が違う',
            default => null,
        };
    }

    /**
     * 返金のイベントの返金の状態。charge.refunded は返金が成り立った知らせなので SUCCEEDED。
     * refund.* は返金の status から決める。知らない値（pending・requires_action など）は PENDING。
     */
    private static function refundStatusOf(WebhookEvent $event): RefundStatus
    {
        if ($event->type === self::CHARGE_REFUNDED_EVENT) {
            return RefundStatus::Succeeded;
        }

        return match ($event->refundStatus) {
            'succeeded' => RefundStatus::Succeeded,
            'failed', 'canceled' => RefundStatus::Failed,
            default => RefundStatus::Pending,
        };
    }

    /**
     * 返金の状態を $from から $to に書いてよいか。SUCCEEDED と FAILED は終わりの状態で、ほかへ動かさない
     * （同じ状態のままなら、返金の ID を埋めるためだけに通す）。
     */
    private static function canMove(?RefundStatus $from, RefundStatus $to): bool
    {
        return $from === null || $from === RefundStatus::Pending || $from === $to;
    }

    /**
     * 扱わずに受けた。ログには種類と理由だけを出す。
     */
    private static function skipped(WebhookEvent $event, string $reason): void
    {
        Log::info('Stripe の通知を扱わずに受けました。', ['type' => $event->type, 'reason' => $reason]);
    }

    /**
     * どちらかが無いか、両方あって同じか（期限切れの決済画面は PaymentIntent を持たないことがある。
     * charge.refunded は返金の ID を持たないことがある）。
     */
    private static function matchesWhenKnown(?string $stored, ?string $incoming): bool
    {
        return $stored === null || $incoming === null || $stored === $incoming;
    }

    /**
     * @return Builder<Order>
     */
    private static function orders(): Builder
    {
        return Order::query()->withoutGlobalScope(KitchenScope::class);
    }
}
