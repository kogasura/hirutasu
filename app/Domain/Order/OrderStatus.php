<?php

declare(strict_types=1);

namespace App\Domain\Order;

/**
 * 注文の状態（設計書 §5-3・§10-3）。
 * 値は orders.status の CHECK と同じ。値を足すときは CHECK も作り直す。
 */
enum OrderStatus: string
{
    case Pending = 'PENDING';
    case Paid = 'PAID';
    case Canceled = 'CANCELED';
    case Expired = 'EXPIRED';
}
