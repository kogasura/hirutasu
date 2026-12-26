<?php

declare(strict_types=1);

namespace App\Domain\Order;

/**
 * カードの仮押さえと確定の状態（D-116）。注文の状態とは別の列（orders.capture_status・支払いの届いていない注文は NULL）。
 * 値は orders.capture_status の CHECK と同じ。値を足すときは CHECK も作り直す。
 */
enum CaptureStatus: string
{
    /** 仮押さえ中 */
    case Authorized = 'AUTHORIZED';

    /** 確定済み（代金をいただいた） */
    case Captured = 'CAPTURED';

    /** 確定できなかった */
    case CaptureFailed = 'CAPTURE_FAILED';

    /** 解除の手続き中 */
    case Releasing = 'RELEASING';

    /** 解除済み（代金はいただかない） */
    case Released = 'RELEASED';
}
