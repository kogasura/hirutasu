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
    /** 店が入れられる上限のいちばん大きい値（0〜MAX の整数・L-8・メニューの上限のスクロールが 0〜100・ユーザーの決定 2026-12-08） */
    public const int MAX = 100;

    /** 作業員の画面に残りを出す数の境（この数以下で出す・G-1） */
    public const int FEW = 5;

    /**
     * その日の残りの数。上限なしは null。上限を下げて数えた数が上限を超えた日は 0。
     */
    public static function remaining(?int $limit, int $counted): ?int
    {
        return $limit === null ? null : max(0, $limit - $counted);
    }

    /**
     * 作業員の画面の品目の札（G-1）。残り 0 は「売り切れ」、FEW 以下は「残り N 個」。上限なし（null）と FEW より多い残りは出さない（null）。
     */
    public static function label(?int $remaining): ?string
    {
        if ($remaining === null || $remaining > self::FEW) {
            return null;
        }

        return $remaining <= 0 ? '売り切れ' : '残り '.$remaining.' 個';
    }
}
