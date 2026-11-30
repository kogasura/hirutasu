<?php

declare(strict_types=1);

namespace App\Domain\Order;

/**
 * 返金の状態（設計書 §5-3・§10-3）。注文の状態とは別の列（orders.refund_status・返金していなければ NULL）。
 * 値は orders.refund_status の CHECK と同じ。値を足すときは CHECK も作り直す。
 */
enum RefundStatus: string
{
    case Pending = 'PENDING';
    case Succeeded = 'SUCCEEDED';
    case Failed = 'FAILED';
}
