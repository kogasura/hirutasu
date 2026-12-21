<?php

declare(strict_types=1);

namespace App\Domain\Site;

/**
 * 運営の画面の「注文」の列の字（docs/admin-design.md S-12・§6・D-83）。現場 × 店の QR 1 枚ごとに決める。
 * 可になるのは、QR が有効・現場が稼働・店が掲載中の 3 つがそろったときだけ。
 * そろわないときは「不可（理由）」。理由が重なったら、QR → 現場 → 店 の順で先の 1 つを出す。
 * 注文者の入口（App\Services\Guest\GuestAccess）は、ほかに売り手の版も見る。この字はその判定の代わりにはならない。
 */
final class OrderAvailability
{
    public static function label(bool $qrActive, bool $siteActive, bool $kitchenListed): string
    {
        return match (false) {
            $qrActive => '不可（QR が停止）',
            $siteActive => '不可（現場が停止）',
            $kitchenListed => '不可（店が停止）',
            default => '可',
        };
    }
}
