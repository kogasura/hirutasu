<?php

declare(strict_types=1);

namespace App\Domain\Order;

/**
 * 受取番号の見せ方（設計書 §6-5・D-78）。DB には 1 からの連番のまま持ち、画面とメールでは 4 桁にそろえる。
 */
final class ReceiptNumber
{
    private const int DIGITS = 4;

    /**
     * 「0001」の形。9999 を超えたら切らずにそのまま出す。
     */
    public static function format(int $receiptNo): string
    {
        return str_pad((string) $receiptNo, self::DIGITS, '0', STR_PAD_LEFT);
    }
}
