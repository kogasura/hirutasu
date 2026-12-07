<?php

declare(strict_types=1);

namespace App\Domain\Menu;

/**
 * 品目ごとの 1 日の上限（設計書 D-65・§6-5・計画 docs/plan/menu-daily-limit.md の L-3）。
 * 上限（menu_items.daily_limit）は NULL が上限なし、0 が売り切れ。
 * 数えた数（PAID と期限の中の PENDING の明細の数）は DailyLimitCounts が出す。
 */
final class DailyLimit
{
    /**
     * その日の残りの数。上限なしは null。上限を下げて数えた数が上限を超えた日は 0。
     */
    public static function remaining(?int $limit, int $counted): ?int
    {
        return $limit === null ? null : max(0, $limit - $counted);
    }
}
