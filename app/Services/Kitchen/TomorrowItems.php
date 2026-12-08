<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Menu\DailyLimit;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\ServiceDay;
use App\Services\Order\DailyLimitCounts;
use DateTimeInterface;

/**
 * 弁当屋の「明日」と「今日」の品目ごとの行（設計書 §13-2・K-10・D-65・計画 menu-limit-edit の E-10）。読むだけで、何も書かない。
 * 名前は明日の画面から始まった名残。今日の画面は今日の日（DayCounts::today）を渡し、注文のある行だけに絞って出す。
 * 店の文脈の中で、文脈の店を渡して呼ぶ。品目とお弁当の日は文脈の店の物だけを引く（BelongsToKitchen の scope）。
 * 品目は消していない物を全部（休みも）、メニューの並び順で。上限は受付中の全部の日に効くので、次のお弁当の日が無くても行を出す。
 * 日（DayCounts::next か DayCounts::today）があれば、いまの数（PAID の数・byItem）と、上限のある品目の残りを足す。
 * 残りは作業員の画面と同じ数え（DailyLimitCounts の PAID と期限の中の PENDING・DailyLimit::remaining）。お弁当の日の行がまだ無ければ数えた数は 0。
 * 注文はあるが品目を消した物は、上限を持たない行（listed が false）として末尾に足す（合計と行の数を食い違わせない）。
 */
final class TomorrowItems
{
    /**
     * @param  array{date: string, lines: list<array{menuItemId: int, name: string, quantity: int}>, byItem: array<int, int>}|null  $day  DayCounts::next か DayCounts::today の戻り
     * @return list<array{name: string, resting: bool, listed: bool, limit: int|null, remaining: int|null, count: int|null}>
     */
    public static function of(Kitchen $kitchen, ?array $day, DateTimeInterface $now): array
    {
        $items = array_values(MenuItem::query()->orderBy('sort_order')->orderBy('id')->get()->all());
        $counted = $day === null ? [] : self::counted($kitchen, $day['date'], $items, $now);

        $rows = array_map(static fn (MenuItem $item): array => [
            'name' => $item->name,
            'resting' => $item->is_resting,
            'listed' => true,
            'limit' => $item->daily_limit,
            'remaining' => $day === null ? null : DailyLimit::remaining($item->daily_limit, $counted[$item->id] ?? 0),
            'count' => $day === null ? null : ($day['byItem'][$item->id] ?? 0),
        ], $items);

        $live = array_map(static fn (MenuItem $item): int => $item->id, $items);

        foreach ($day['lines'] ?? [] as $line) {
            if (! in_array($line['menuItemId'], $live, true)) {
                $rows[] = ['name' => $line['name'], 'resting' => false, 'listed' => false, 'limit' => null, 'remaining' => null, 'count' => $line['quantity']];
            }
        }

        return $rows;
    }

    /**
     * 上限のある品目の、その日（JST の 'Y-m-d'）に数えた数（品目の id => 数）。上限のある品目が無い・お弁当の日の行がまだ無い日は空（0 と同じ）。
     *
     * @param  list<MenuItem>  $items
     * @return array<int, int>
     */
    private static function counted(Kitchen $kitchen, string $date, array $items, DateTimeInterface $now): array
    {
        $limited = array_values(array_map(
            static fn (MenuItem $item): int => $item->id,
            array_filter($items, static fn (MenuItem $item): bool => $item->daily_limit !== null),
        ));

        if ($limited === []) {
            return [];
        }

        $dayId = ServiceDay::query()->where('service_date', $date)->value('id');

        return is_int($dayId) ? DailyLimitCounts::of($kitchen->id, $dayId, $limited, $now) : [];
    }
}
