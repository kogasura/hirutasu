<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Domain\Audit\ActorType;
use App\Domain\Order\CaptureStatus;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\RefundStatus;
use App\Domain\ServiceDay\ServiceDayStatus;
use App\Jobs\RequestRefund;
use App\Models\Order;
use App\Models\Scopes\KitchenScope;
use App\Models\ServiceDay;
use App\Services\Audit\AuditLogger;
use App\Support\Database\UnscopedAccess;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 注文者の取消（G-03・設計書 §6-3 G-6・§12-1・M3 の計画 PR-12・A-5・A-14・A-16）。
 * 取り消せるのは、PAID で、お弁当の日が OPEN で、締切（お弁当の日の行に焼き込んだ cutoff_at）より前の注文だけ。締切ちょうどは断る。
 *
 * 順（§12-1・Stripe を呼んでいる間に tx を持たない）:
 * 1. 注文の行は、呼ぶ側が tx の外で引いて渡す（GuestOrderView::find）。その service_day_id と kitchen_id から日を知る。
 * 2. tx: 最初の読みでお弁当の日の行を FOR UPDATE → 注文の行を FOR UPDATE（A-5）。時刻はロックを取った後に取る
 *    （ロックを待った分だけ遅れても、締切を過ぎた取消を通さない）。
 *    取り消せるなら CANCELED にし、監査を 1 行（GUEST・A-16）。仮押さえ中（AUTHORIZED）なら capture_status=RELEASING（解除を頼む・D-116）、
 *    そうでなければ（仮押さえに切り替える前の即時決済の注文）refund_status=PENDING（返金を頼む）。
 * 3. tx を閉じてから、解除か返金の依頼を RequestRefund のジョブに積む（要求の中で Stripe を待たない・A-14）。
 *    もう CANCELED の注文（二度押し）は書かず、ジョブも積まないので、依頼は 1 回だけ。
 *    ジョブを積めなくても、依頼が通らなくても、取消は確定のまま（依頼し損ねは片付けの拾い直し S-2 が受ける）。
 *
 * 監査の metadata とログに PII と決済の ID を書かない。
 */
#[UnscopedAccess(reason: '公開の経路は店の文脈を張らず、完了画面のトークンで引いた注文の id と kitchen_id で絞って引く（§11-2 の 3・計画 A-4）')]
final class OrderCancellation
{
    /** 取り消した（ジョブを積んだ） */
    public const string CANCELED = 'canceled';

    /** もう取り消してある（二度押し）。何も書かない */
    public const string ALREADY_CANCELED = 'already_canceled';

    /** 取消の期限を過ぎた（締切の後か、お弁当の日が OPEN でない） */
    public const string CLOSED = 'closed';

    /** 取り消せる注文でない（PAID でない） */
    public const string NOT_CANCELABLE = 'not_cancelable';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 取消の期限の内か（締切ちょうどは期限の外）。完了画面の出し分けと、tx の中の判定が同じこれを使う。
     */
    public static function allows(OrderStatus $orderStatus, ServiceDayStatus $dayStatus, DateTimeInterface $cutoffAt, DateTimeInterface $now): bool
    {
        return $orderStatus === OrderStatus::Paid && $dayStatus === ServiceDayStatus::Open && $now < $cutoffAt;
    }

    /**
     * 注文を取り消す。
     *
     * @param  Order  $found  tx の外で引いた注文（完了画面のトークンで引いた行）
     * @return self::CANCELED|self::ALREADY_CANCELED|self::CLOSED|self::NOT_CANCELABLE
     */
    public function cancel(Order $found): string
    {
        $outcome = DB::transaction(fn (): string => $this->apply($found->service_day_id, $found->kitchen_id, $found->id));

        if ($outcome === self::CANCELED) {
            try {
                RequestRefund::dispatch($found->id, ActorType::Guest);
            } catch (Throwable $e) {
                // 取消は確定している。依頼し損ねた解除と返金は片付けが拾い直す
                report($e);
            }
        }

        return $outcome;
    }

    /**
     * ロックの下で決めて書く。
     *
     * @return self::CANCELED|self::ALREADY_CANCELED|self::CLOSED|self::NOT_CANCELABLE
     */
    private function apply(int $dayId, int $kitchenId, int $orderId): string
    {
        // tx の最初の文（A-5）。これより前に SELECT を置かない
        $day = ServiceDay::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->whereKey($dayId)
            ->where('kitchen_id', $kitchenId)
            ->lockForUpdate()
            ->first();
        $order = Order::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->whereKey($orderId)
            ->where('kitchen_id', $kitchenId)
            ->lockForUpdate()
            ->first();

        if ($day === null || $order === null) {
            return self::NOT_CANCELABLE;
        }

        // 受取番号のある CANCELED は、受けた後に取り消した注文（受取番号の無い CANCELED は受けられなかった支払い）
        if ($order->status === OrderStatus::Canceled && $order->receipt_no !== null) {
            return self::ALREADY_CANCELED;
        }

        if ($order->status !== OrderStatus::Paid) {
            return self::NOT_CANCELABLE;
        }

        if (! self::allows($order->status, $day->status, $day->cutoff_at, CarbonImmutable::now('UTC'))) {
            return self::CLOSED;
        }

        StateWrites::run(fn (): bool => $order->forceFill([
            'status' => OrderStatus::Canceled,
            ...$order->capture_status === CaptureStatus::Authorized
                ? ['capture_status' => CaptureStatus::Releasing]
                : ['refund_status' => RefundStatus::Pending],
        ])->save());

        $this->audit->write(ActorType::Guest, null, 'order.canceled', 'order', $order->id, [
            'detail' => ['from' => OrderStatus::Paid->value, 'reason' => 'guest'],
        ]);

        return self::CANCELED;
    }
}
