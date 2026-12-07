<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Domain\Order\OrderStatus;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Scopes\KitchenScope;
use App\Support\Database\UnscopedAccess;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * 品目ごとの 1 日の上限（D-65）で数える数（設計書 §6-5・計画 docs/plan/menu-daily-limit.md の L-2）。数え方はこの 1 か所。
 * お弁当の日ごと・品目ごとに、全部の現場の注文の明細の数を足す。数えるのは PAID と、決済画面の期限の中の PENDING（hold_expires_at が今より後）。
 * 「今」は PHP で決めた時刻を渡す（SQL の NOW() を使わない）。注文は渡した店の id で絞る（店の id は入力で受けない）。
 * 読むだけでロックを取らない。注文の作成（OrderPlacement の tx1）は、お弁当の日の行を握った後に呼ぶ（作成が一列に並ぶ・§12-1）。
 */
#[UnscopedAccess(reason: '公開の経路は店の文脈を張らず、QR の行から決まった店の id で絞って引く（§11-2 の 3・計画 A-4）')]
final class DailyLimitCounts
{
    /**
     * 品目の id => 数えた数。注文の無い品目は 0。
     *
     * @param  list<int>  $menuItemIds
     * @return array<int, int>
     */
    public static function of(int $kitchenId, int $serviceDayId, array $menuItemIds, DateTimeInterface $now): array
    {
        if ($menuItemIds === []) {
            return [];
        }

        $counted = array_fill_keys($menuItemIds, 0);

        foreach (OrderLine::query()
            ->whereIn('order_id', self::countedOrders($kitchenId, $serviceDayId, $now)->select('id'))
            ->whereIn('menu_item_id', $menuItemIds)
            ->groupBy('menu_item_id')
            ->selectRaw('menu_item_id, SUM(quantity) AS quantity')
            ->get() as $line) {
            $counted[$line->menu_item_id] = $line->quantity;
        }

        return $counted;
    }

    /**
     * その店のそのお弁当の日の、数える注文（PAID と、期限の中の PENDING）。
     *
     * @return Builder<Order>
     */
    private static function countedOrders(int $kitchenId, int $serviceDayId, DateTimeInterface $now): Builder
    {
        // 期限切れの見極め（OrderSweeper の hold_expires_at <= 今）の裏返し
        $at = CarbonImmutable::instance($now)->utc()->format('Y-m-d H:i:s.u');

        return Order::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $kitchenId)
            ->where('service_day_id', $serviceDayId)
            ->where(static fn (Builder $orders): Builder => $orders
                ->where('status', OrderStatus::Paid->value)
                ->orWhere(static fn (Builder $pending): Builder => $pending
                    ->where('status', OrderStatus::Pending->value)
                    ->where('hold_expires_at', '>', $at)));
    }
}
