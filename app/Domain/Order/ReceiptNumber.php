<?php

declare(strict_types=1);

namespace App\Domain\Order;

/**
 * 受取番号の見せ方（設計書 §6-5・D-80）。「A-0123」= 現場 × 店の記号 ＋ その組の通し番号。
 * 通し番号は DB に戻さない数で持ち、見せるときだけ 4 桁にする（9999 の次は 0001）。
 * 記号を持たない注文（D-80 より前に受けた物と、組に記号が無いときに受けた物）は、その日の連番を「No.0001」の形で出す（D-78）。
 */
final class ReceiptNumber
{
    private const int DIGITS = 4;

    private const int CYCLE = 9999;

    public static function format(int $receiptNo, ?string $code, ?int $seq): string
    {
        return $code !== null && $seq !== null
            ? $code.'-'.self::pad(($seq - 1) % self::CYCLE + 1)
            : 'No.'.self::pad($receiptNo);
    }

    private static function pad(int $number): string
    {
        return str_pad((string) $number, self::DIGITS, '0', STR_PAD_LEFT);
    }
}
