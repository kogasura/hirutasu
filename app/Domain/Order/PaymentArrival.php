<?php

declare(strict_types=1);

namespace App\Domain\Order;

/**
 * 支払いが届いたときの判定（設計書 §5-3・§12-1）。純粋な関数だけを持つ。
 *
 * 判定は締切の時刻を見ず、ロックの下で読んだ「お弁当の日が OPEN か」と「店が止められているか」だけで決める。
 * 仮押さえで届いた支払いの「返金」は、仮押さえの解除のこと（どちらにするかは PaymentRecorder が決める・D-116）。
 * - PENDING・EXPIRED: 日が OPEN で店が止められていなければ PAID。そうでなければ CANCELED にして返金する
 *   （期限切れの後の支払いも PENDING と同じに判定し直す・上限は見ない・D-37）。
 * - CANCELED: PAID に戻さず、返金する（取消済みに届いた）。Webhook の再送でも同じ判定になる（CancelAndRefund の注）。
 * - PAID: Keep（何も変えない。同じ受取番号を返すのは呼び出し側・§12-1）。
 */
enum PaymentArrival
{
    /** PAID にして受取番号を振る */
    case MarkPaid;

    /**
     * CANCELED にして返金する（既に CANCELED なら状態はそのままで返金する）。
     * 返金か解除を既に頼んだか（refund_id・refund_status・capture_status）の判断は呼ぶ側（RefundRequester）が持つ。
     */
    case CancelAndRefund;

    /** 何も変えない */
    case Keep;

    public static function decide(OrderStatus $status, bool $dayIsOpen, bool $kitchenSuspended): self
    {
        return match ($status) {
            OrderStatus::Paid => self::Keep,
            OrderStatus::Canceled => self::CancelAndRefund,
            OrderStatus::Pending, OrderStatus::Expired => $dayIsOpen && ! $kitchenSuspended
                ? self::MarkPaid
                : self::CancelAndRefund,
        };
    }
}
