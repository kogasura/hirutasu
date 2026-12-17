<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Geo\MapsLink;
use App\Domain\Order\OrderStatus;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ServiceDay;

/**
 * 弁当屋の「今日」と「明日」の配達先ごとの内訳（設計書 §13-2・D-73）。読むだけで、何も書かない。
 * 店の文脈の中で呼ぶ。お弁当の日と注文は文脈の店の物だけを引く（BelongsToKitchen の scope）。店の id は入力で受けない。
 * 数えるのは DayCounts と同じく PAID の注文だけ。配達先の数を足すと、その日の合計と同じになる。
 * 現場の名前と住所は注文の時の控え（snapshot）から出す。途中で現場を直したら、受取番号がいちばん大きい注文の控えを出す。
 * 住所を出すが、店が日に何度も開く画面なので、読んだ監査は書かない（D-73）。
 */
final class DaySites
{
    /**
     * その日（JST の 'Y-m-d'）の配達先。並びは現場の id の順、中の注文は受取番号の順。
     *
     * @return list<array{siteId: int, name: string, address: string, mapUrl: string, total: int, orders: list<array{receiptNumber: string, lines: list<array{name: string, quantity: int}>}>}>
     */
    public static function of(string $date): array
    {
        $orders = Order::query()
            ->whereIn('service_day_id', ServiceDay::query()->where('service_date', $date)->select('id'))
            ->where('status', OrderStatus::Paid->value)
            ->with('lines')
            ->orderBy('site_id')
            ->orderBy('receipt_no')
            ->get();

        $sites = [];

        foreach ($orders as $order) {
            $lines = array_values($order->lines->sortBy('id')->map(static fn (OrderLine $line): array => [
                'name' => $line->name,
                'quantity' => $line->quantity,
            ])->all());
            $before = $sites[$order->site_id] ?? null;

            $sites[$order->site_id] = [
                'siteId' => $order->site_id,
                'name' => $order->site_name_snapshot,
                'address' => $order->site_address_snapshot,
                'mapUrl' => MapsLink::directions($order->site_prefecture_snapshot, $order->site_address_snapshot),
                'total' => ($before['total'] ?? 0) + array_sum(array_column($lines, 'quantity')),
                // PAID の注文は受取番号を持つ（表の CHECK）
                'orders' => [...($before['orders'] ?? []), ['receiptNumber' => (string) $order->receiptNumber(), 'lines' => $lines]],
            ];
        }

        return array_values($sites);
    }
}
