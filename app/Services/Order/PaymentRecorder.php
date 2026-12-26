<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Order\CaptureStatus;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\PaymentArrival;
use App\Domain\Order\RefundStatus;
use App\Domain\ServiceDay\ServiceDayStatus;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Scopes\KitchenScope;
use App\Models\ServiceDay;
use App\Services\Audit\AuditLogger;
use App\Support\Alert;
use App\Support\Database\UnscopedAccess;
use App\Support\StateWrites;
use App\Support\Stripe\Dto\PayerContact;
use App\Support\Stripe\Dto\PaymentIntentState;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\StripeGateway;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 支払いが届いた注文を、PAID にするか、取り消してお金を戻すかを決めて書く（設計書 §12-1・§5-3・M3 の計画 PR-11a）。
 * お金を戻す道は、仮押さえなら解除、確定済み（仮押さえに切り替える前の決済画面）なら返金（D-116）。
 * 呼ぶのは Webhook（StripeEventHandler）と、片付けの払い済みの枝（PR-14）。呼ぶ側は決済画面が complete なのを確かめてから呼ぶ。
 * Stripe を呼んでいる間に tx を持たない（引き直しは tx の前・解除と返金の依頼は tx を閉じてから）。
 *
 * 順（§12-1）:
 * 0. tx の外で PaymentIntent を引き直す。決済画面の payment_status は、仮押さえの完了で何になるかが決まらないので見ない（D-116）。
 *    requires_capture（仮押さえ）か succeeded（確定済み）だけを受け、ほかは何も書かず、まだか（NotYet）、仮押さえが解けているか（canceled・Released）を返す。
 * 1. tx の外で、注文 ID から注文のお弁当の日と店を引く（tx の中で、日の行より先に注文の行を読まない）。
 *    注文が見つからなければ、払われたのに注文が無い支払いなので、tx を開かずにアラート（注文 ID だけ）。
 * 2. tx の最初の読みで、お弁当の日の行を FOR UPDATE → 注文の行を FOR UPDATE。
 * 3. 決済画面の ID と PaymentIntent が注文の行と一致するか（行がまだ持っていなければ通す・A-20）。違えば何もしない（warning を残す）。
 * 4. 金額（amount_total）と通貨（jpy）を注文の amount と照らす（A-13）。違えば PAID にせず、監査を書き、tx の後にアラート。
 * 5. PaymentArrival で判定する。判定は締切の時刻を見ず、ロックの下で読んだ「日が OPEN か」と「店が SUSPENDED か」だけ（Q-20）。
 *    - PAID にする: その日の連番は max(receipt_no)+1（日の行のロックの下で読む）・受取番号の記号と通し番号は ReceiptSequence（組の行を握る・D-80）・paid_at。
 *      capture_status は、仮押さえなら AUTHORIZED（期限の capture_before も書く）、確定済みなら CAPTURED（captured_at は今）。
 *    - 取り消して解除か返金: 締めた後・店が SUSPENDED・取消済みに届いた。仮押さえなら capture_status=RELEASING（refund_status は書かない）、
 *      確定済みなら CAPTURED にし、返金の状態がまだ無ければ PENDING。
 *    - 既に PAID: 何も変えない（同じ受取番号のまま・冪等）。
 *    どちらの枝でも、PaymentIntent を同じ tx で書く（確定・解除・返金の依頼に要る）。
 *    決済画面の ID も、行がまだ持っていなければ（作成の tx2 の前に届いた）同じ tx で書く（後の照らしと片付けの手がかり）。
 * 6. 取り消す枝は、tx を閉じてから RefundRequester で頼む（もう頼んであれば、RefundRequester が何もしない）。
 * 7. 今回 PAID にした枝だけ、tx を閉じてから注文完了のメールを積む（OrderPaidMailer・D-79）。再送で来た既に PAID の注文には送らない。
 *
 * 監査（A-16）: PAID・自動の CANCELED・金額の食い違いに 1 行ずつ。metadata に PII と決済の ID を書かない。
 * ログとアラートに出すのは注文 ID と金額だけ。決済の ID と customer_details を出さない。
 */
#[UnscopedAccess(reason: 'Webhook と片付けは店の文脈を張らず、注文 ID で注文の行を引き、その kitchen_id で絞る（§11-2 の 3・計画 A-4）')]
final class PaymentRecorder
{
    /** 受ける通貨 */
    private const string CURRENCY = 'jpy';

    /** tx の後に解除か返金を頼む */
    private const string AFTER_REFUND = 'refund';

    /** tx の後に金額の食い違いのアラートを出す */
    private const string AFTER_MISMATCH = 'mismatch';

    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly RefundRequester $refunds,
        private readonly AuditLogger $audit,
        private readonly OrderPaidMailer $mailer,
    ) {}

    /**
     * 支払いが届いた注文を書く。注文が無い・この注文の支払いでなければ何もしない。
     *
     * @param  ?int  $amountTotal  決済画面の合計（円）
     * @param  ActorType  $actor  呼んだ側（Webhook は WEBHOOK・片付けは CRON）。監査の行と、解除か返金の依頼に渡す
     * @param  ?PayerContact  $payer  注文完了のメールの宛先。無ければメールを送らない。DB・監査・ログに書かない
     * @return PaymentRecordResult Handled のほか（NotYet・Released）は、何も書いていない
     *
     * @throws StripeRequestFailed PaymentIntent を引けない（何も書いていない。Webhook は再送、片付けは次の回に任せる）
     */
    public function record(
        int $orderId,
        string $sessionId,
        string $paymentIntentId,
        ?int $amountTotal,
        ?string $currency,
        ActorType $actor,
        ?PayerContact $payer,
    ): PaymentRecordResult {
        $intent = $this->stripe->retrievePaymentIntent($paymentIntentId);

        if ($intent->status === 'canceled') {
            return PaymentRecordResult::Released;
        }

        if ($intent->status !== 'requires_capture' && $intent->status !== 'succeeded') {
            return PaymentRecordResult::NotYet;
        }

        // tx の外で、注文からお弁当の日を知る
        $found = self::orders()->whereKey($orderId)->first(['id', 'service_day_id', 'kitchen_id']);

        if ($found === null) {
            Log::warning('支払いが届いた注文が見つかりません。');
            Alert::send(
                "支払いが届いた注文が見つかりません（注文 {$orderId}）",
                "注文 {$orderId} の支払いが済んだ通知が届きましたが、注文の行がありません。支払い済みにも返金にもしていません。"
                .'Stripe のダッシュボードで支払いを確かめ、人の手で、仮押さえのキャンセルか返金を決めてください。',
            );

            return PaymentRecordResult::Handled;
        }

        $outcome = DB::transaction(fn (): Order|string|null => $this->apply(
            $found->service_day_id,
            $found->kitchen_id,
            $orderId,
            $sessionId,
            $intent,
            $amountTotal,
            $currency,
            $actor,
        ));

        if ($outcome instanceof Order && $payer !== null) {
            $this->mailer->queue($outcome, $payer);
        }

        if ($outcome === self::AFTER_REFUND) {
            $this->refunds->requestById($orderId, $actor);
        }

        if ($outcome === self::AFTER_MISMATCH) {
            Alert::send(
                "支払いの金額が注文と合いません（注文 {$orderId}）",
                "注文 {$orderId} に届いた支払いの金額か通貨が注文と違うので、支払い済みにしませんでした（金額は監査の記録にあります）。"
                .'Stripe のダッシュボードで支払いを確かめ、人の手で、仮押さえのキャンセルか返金を決めてください。',
            );
        }

        return PaymentRecordResult::Handled;
    }

    /**
     * ロックの下で決めて書く。tx の後にすること（解除か返金・アラート）を返す。今回 PAID にしたときは、その注文を返す。
     *
     * @return Order|self::AFTER_*|null
     */
    private function apply(
        int $dayId,
        int $kitchenId,
        int $orderId,
        string $sessionId,
        PaymentIntentState $intent,
        ?int $amountTotal,
        ?string $currency,
        ActorType $actor,
    ): Order|string|null {
        $day = ServiceDay::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->whereKey($dayId)
            ->where('kitchen_id', $kitchenId)
            ->lockForUpdate()
            ->first();
        $order = self::orders()->whereKey($orderId)->where('kitchen_id', $kitchenId)->lockForUpdate()->first();

        if ($day === null || $order === null) {
            return null;
        }

        if (! self::sameOrUnset($order->checkout_session_id, $sessionId)
            || ! self::sameOrUnset($order->payment_intent_id, $intent->id)) {
            Log::warning('届いた支払いの決済画面か PaymentIntent が注文と違うので、扱いませんでした。');

            return null;
        }

        if ($amountTotal !== $order->amount || $currency === null || strtolower($currency) !== self::CURRENCY) {
            $this->audit->write($actor, null, 'order.payment_amount_mismatch', 'order', $order->id, [
                'detail' => ['orderAmount' => $order->amount, 'amountTotal' => $amountTotal, 'currency' => $currency],
            ]);

            return self::AFTER_MISMATCH;
        }

        $dayIsOpen = $day->status === ServiceDayStatus::Open;
        $kitchenSuspended = Kitchen::query()->withTrashed()->whereKey($kitchenId)->value('status') === KitchenStatus::Suspended;
        $decision = PaymentArrival::decide($order->status, $dayIsOpen, $kitchenSuspended);

        if ($decision === PaymentArrival::MarkPaid) {
            $this->markPaid($order, $day, $sessionId, $intent, $actor);

            return $order;
        }

        return match ($decision) {
            PaymentArrival::CancelAndRefund => $this->cancel($order, $sessionId, $intent, $dayIsOpen ? 'kitchen_suspended' : 'day_not_open', $actor),
            PaymentArrival::Keep => null,
        };
    }

    private function markPaid(Order $order, ServiceDay $day, string $sessionId, PaymentIntentState $intent, ActorType $actor): void
    {
        $max = self::orders()->where('service_day_id', $day->id)->where('kitchen_id', $day->kitchen_id)->max('receipt_no');
        $receiptNo = (is_numeric($max) ? (int) $max : 0) + 1;
        $from = $order->status;
        $now = CarbonImmutable::now('UTC');

        StateWrites::run(fn (): bool => $order->forceFill([
            'status' => OrderStatus::Paid,
            'receipt_no' => $receiptNo,
            ...ReceiptSequence::next($order->site_id, $order->kitchen_id),
            'paid_at' => $now,
            'checkout_session_id' => $order->checkout_session_id ?? $sessionId,
            'payment_intent_id' => $intent->id,
            ...self::isCaptured($intent)
                ? ['capture_status' => CaptureStatus::Captured, 'captured_at' => $now]
                : ['capture_status' => CaptureStatus::Authorized, 'capture_before' => $intent->captureBefore],
        ])->save());

        $this->audit->write($actor, null, 'order.paid', 'order', $order->id, [
            'detail' => ['from' => $from->value, 'receiptNo' => $receiptNo, 'receiptNumber' => $order->receiptNumber()],
        ]);
    }

    /**
     * 取り消して、解除（仮押さえ）か返金（確定済み）に回す。もう CANCELED なら状態は変えない（監査も書かない）。
     * 引き直しの後に進んだ状態（CAPTURED・RELEASED など）を、仮押さえの返事で RELEASING に戻さない。
     *
     * @param  'day_not_open'|'kitchen_suspended'  $reason  監査に書く理由（もう CANCELED のときは使わない）
     * @return self::AFTER_REFUND
     */
    private function cancel(Order $order, string $sessionId, PaymentIntentState $intent, string $reason, ActorType $actor): string
    {
        $from = $order->status;

        // 変わった列が無ければ、save() は UPDATE も updated_at の書き換えもしない
        StateWrites::run(fn (): bool => $order->forceFill([
            'status' => OrderStatus::Canceled,
            'checkout_session_id' => $order->checkout_session_id ?? $sessionId,
            'payment_intent_id' => $intent->id,
            ...self::isCaptured($intent)
                ? [
                    'capture_status' => CaptureStatus::Captured,
                    'captured_at' => $order->captured_at ?? CarbonImmutable::now('UTC'),
                    'refund_status' => $order->refund_status ?? RefundStatus::Pending,
                ]
                : ['capture_status' => $order->capture_status ?? CaptureStatus::Releasing],
        ])->save());

        if ($from !== OrderStatus::Canceled) {
            $this->audit->write($actor, null, 'order.canceled', 'order', $order->id, [
                'detail' => ['from' => $from->value, 'reason' => $reason],
            ]);
        }

        return self::AFTER_REFUND;
    }

    /**
     * 代金が確定済みか（仮押さえに切り替える前の、即時決済の決済画面）。
     */
    private static function isCaptured(PaymentIntentState $intent): bool
    {
        return $intent->status === 'succeeded';
    }

    /**
     * 注文の行の値がまだ無いか、届いた値と同じか。
     */
    private static function sameOrUnset(?string $stored, ?string $incoming): bool
    {
        return $stored === null || $stored === $incoming;
    }

    /**
     * @return Builder<Order>
     */
    private static function orders(): Builder
    {
        return Order::query()->withoutGlobalScope(KitchenScope::class);
    }
}
