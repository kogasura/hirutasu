<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Models\Order;
use App\Models\Scopes\KitchenScope;
use App\Models\SiteQr;
use App\Support\Database\UnscopedAccess;

/**
 * 現場 × 店の組の、次の受取番号を決める（設計書 §6-5・§12-1・D-80）。日が変わっても 1 に戻さない。
 * 呼ぶ側の tx の中で、お弁当の日の行 → 注文の行を握った後に呼ぶ。組の行（site_qrs）を FOR UPDATE で握ってから
 * max+1 を読むので、別の日の注文が同時に PAID になっても重ならない。
 * 握る間は、同じ組の注文の作成（site_qrs への外部キーの共有ロック）も待つ。
 */
#[UnscopedAccess(reason: 'Webhook と片付けは店の文脈を張らず、注文の行の現場と店の id で絞って数える（§11-2 の 3・計画 A-4）')]
final class ReceiptSequence
{
    /**
     * 注文の行に書く 2 つの列。組に記号が無ければどちらも null（番号は今までの No. の形で出る）。
     *
     * @return array{receipt_code: string|null, receipt_seq: int|null}
     */
    public static function next(int $siteId, int $kitchenId): array
    {
        $code = SiteQr::query()->where('site_id', $siteId)->where('kitchen_id', $kitchenId)->lockForUpdate()->firstOrFail()->receipt_code;

        if ($code === null) {
            return ['receipt_code' => null, 'receipt_seq' => null];
        }

        $max = Order::query()->withoutGlobalScope(KitchenScope::class)->where('site_id', $siteId)->where('kitchen_id', $kitchenId)->max('receipt_seq');

        return ['receipt_code' => $code, 'receipt_seq' => (is_numeric($max) ? (int) $max : 0) + 1];
    }
}
