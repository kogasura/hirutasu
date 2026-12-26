<?php

declare(strict_types=1);

namespace App\Services\Order;

/**
 * 届いた支払いを PaymentRecorder がどう扱ったか（D-116）。
 */
enum PaymentRecordResult
{
    /** 仮押さえか確定済みの支払いとして扱った */
    case Handled;

    /** 支払いがまだ済んでいない（processing など）。何も書いていない */
    case NotYet;

    /** 仮押さえが解けている（canceled。期限切れ・ダッシュボードでのキャンセル）。何も書いていない */
    case Released;
}
