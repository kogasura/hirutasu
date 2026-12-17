<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Site\ReceiptCode;
use App\Models\SiteQr;

/**
 * 現場 × 店の組に配る、受取番号の記号を決める（設計書 §10-3・D-80）。
 * 同じ店の中と、同じ現場の中で重ならない。止めた QR の記号も使い回さない。
 */
final class ReceiptCodes
{
    /**
     * 書く側が現場の行と店の行を FOR UPDATE で握ってから呼ぶ（握らないと、重なった 2 つが同じ記号を選び、一意で落ちる）。
     */
    public static function nextFor(int $siteId, int $kitchenId): string
    {
        $used = [];

        foreach (SiteQr::query()->where('site_id', $siteId)->orWhere('kitchen_id', $kitchenId)->get(['receipt_code']) as $qr) {
            if ($qr->receipt_code !== null) {
                $used[] = $qr->receipt_code;
            }
        }

        return ReceiptCode::next($used);
    }
}
