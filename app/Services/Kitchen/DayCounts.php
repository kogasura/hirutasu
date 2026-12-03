<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Order\OrderStatus;
use App\Domain\ServiceDay\ServiceCalendar;
use App\Domain\Time\JstDate;
use App\Domain\Time\JstLabel;
use App\Models\Kitchen;
use App\Models\KitchenClosure;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ServiceDay;
use App\Services\Order\AcceptingDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * 弁当屋の「今日」と「明日」の画面に出す、お弁当の日と支払い済みの数（設計書 §13-2・K-10・D-52）。読むだけで、何も書かない。
 * 店の文脈の中で、文脈の店を渡して呼ぶ。お弁当の日・休業日・注文は文脈の店の物だけを引く（BelongsToKitchen の scope）。
 * 次のお弁当の日は、注文者のメニューと同じ判定（AcceptingDays・ServiceCalendar の受付中の日の最初）で決める。
 * 数えるのは PAID の注文の明細の数だけ（PENDING・EXPIRED・CANCELED は数えない）。
 */
final class DayCounts
{
    /**
     * 今日（JST）がお弁当の日かと、今日の支払い済みの数（食）。
     *
     * @return array{label: string, isServiceDay: bool, paidTotal: int}
     */
    public function today(Kitchen $kitchen, CarbonImmutable $now): array
    {
        $date = JstDate::dateOf($now);

        return [
            'label' => JstLabel::shortDate($date),
            'isServiceDay' => ServiceCalendar::isServiceDate(
                $date,
                $kitchen->business_weekdays,
                KitchenClosure::query()->where('date', $date)->exists(),
                // 作り済みの日と生きている注文の有無は、注文者のメニューと同じ AcceptingDays の組み立て（今日を含む）
                AcceptingDays::of($kitchen, $now)['created'][$date] ?? null,
            ),
            'paidTotal' => (int) self::paidLines($date)->sum('quantity'),
        ];
    }

    /**
     * 次のお弁当の日（受付中の日の最初）と、その日の締切・受付終了・今入っている支払い済みの数。無ければ null。
     *
     * @return array{label: string, when: string|null, cutoff: string, orderingEnds: string, lines: list<array{name: string, quantity: int}>, total: int}|null
     */
    public function next(Kitchen $kitchen, CarbonImmutable $now): ?array
    {
        $first = AcceptingDays::of($kitchen, $now)['accepting'][0] ?? null;

        if ($first === null) {
            return null;
        }

        // 品目（と注文の時の品名）ごとに足し、数の多い順 → 品目の id → 最初の明細の順に並べる
        $lines = array_values(self::paidLines($first->serviceDate)
            ->groupBy('menu_item_id', 'name')
            ->selectRaw('name, SUM(quantity) AS quantity')
            ->orderByRaw('SUM(quantity) DESC')
            ->orderBy('menu_item_id')
            ->orderByRaw('MIN(id)')
            ->get()
            ->map(static fn (OrderLine $line): array => ['name' => $line->name, 'quantity' => $line->quantity])
            ->all());

        return [
            'label' => JstLabel::shortDate($first->serviceDate),
            'when' => JstLabel::when(JstDate::dateOf($now), $first->serviceDate),
            'cutoff' => JstLabel::shortDateTime($first->cutoffAt),
            'orderingEnds' => JstLabel::shortDateTime($first->orderingEndsAt),
            'lines' => $lines,
            'total' => array_sum(array_column($lines, 'quantity')),
        ];
    }

    /**
     * そのお弁当の日（JST の 'Y-m-d'）の PAID の注文の明細を引く問い合わせ。
     *
     * @return Builder<OrderLine>
     */
    private static function paidLines(string $date): Builder
    {
        // お弁当の日と注文は文脈の店の物だけ（BelongsToKitchen の scope）。明細は店の id を持たないので、注文の id で絞る
        return OrderLine::query()->whereIn('order_id', Order::query()
            ->whereIn('service_day_id', ServiceDay::query()->where('service_date', $date)->select('id'))
            ->where('status', OrderStatus::Paid->value)
            ->select('id'));
    }
}
