<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Order\OrderStatus;
use App\Domain\ServiceDay\CreatedServiceDay;
use App\Domain\ServiceDay\ServiceCalendar;
use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\KitchenClosure;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ServiceDay;
use App\Services\Order\AcceptingDays;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * 弁当屋の「今日」と「明日」の画面に出す、お弁当の日と支払い済みの数（設計書 §13-2・K-10・D-52）。読むだけで、何も書かない。
 * 店の文脈の中で、文脈の店を渡して呼ぶ。お弁当の日・休業日・注文は文脈の店の物だけを引く（BelongsToKitchen の scope）。
 * 次のお弁当の日は、注文者のメニューと同じ判定（AcceptingDays・ServiceCalendar の受付中の日の最初）で決める。
 * 数えるのは PAID の注文の明細の数だけ（PENDING・EXPIRED・CANCELED は数えない）。
 */
final class DayCounts
{
    /** 曜日の字（ISO の番号 → 字） */
    private const array WEEKDAYS = [1 => '月', 2 => '火', 3 => '水', 4 => '木', 5 => '金', 6 => '土', 7 => '日'];

    /** 今日から何日先かの呼び方（無い日は出さない） */
    private const array WHEN = [1 => '明日', 2 => 'あさって'];

    /**
     * 今日（JST）がお弁当の日かと、今日の支払い済みの数（食）。
     *
     * @return array{label: string, isServiceDay: bool, paidTotal: int}
     */
    public function today(Kitchen $kitchen, CarbonImmutable $now): array
    {
        $date = JstDate::dateOf($now);
        $day = ServiceDay::query()->where('service_date', $date)->first();

        $created = $day === null ? null : new CreatedServiceDay(
            serviceDate: $date,
            cutoffAt: $day->cutoff_at,
            status: $day->status->value,
            // 生きている注文の数え方は AcceptingDays の 1 か所。注文は文脈の店の物だけ
            hasPaidOrPendingOrders: AcceptingDays::serviceDayIdsWithLiveOrders(Order::query(), [$day->id]) !== [],
        );

        return [
            'label' => self::dateLabel($date),
            'isServiceDay' => ServiceCalendar::isServiceDate(
                $date,
                $kitchen->business_weekdays,
                KitchenClosure::query()->where('date', $date)->exists(),
                $created,
            ),
            'paidTotal' => $day === null ? 0 : self::paidLines($day->id)['total'],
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

        $day = ServiceDay::query()->where('service_date', $first->serviceDate)->first();
        $paid = $day === null ? ['lines' => [], 'total' => 0] : self::paidLines($day->id);

        return [
            'label' => self::dateLabel($first->serviceDate),
            'when' => self::WHEN[self::daysFrom(JstDate::dateOf($now), $first->serviceDate)] ?? null,
            'cutoff' => self::dateTimeLabel($first->cutoffAt),
            'orderingEnds' => self::dateTimeLabel($first->orderingEndsAt),
            'lines' => $paid['lines'],
            'total' => $paid['total'],
        ];
    }

    /**
     * そのお弁当の日の PAID の注文の明細を、品目（と注文の時の品名）ごとに足した数（多い順）と合計。
     *
     * @return array{lines: list<array{name: string, quantity: int}>, total: int}
     */
    private static function paidLines(int $serviceDayId): array
    {
        // 文脈の店の注文だけ（BelongsToKitchen の scope）。明細は店の id を持たないので、注文の id で絞る
        $orderIds = Order::query()
            ->where('service_day_id', $serviceDayId)
            ->where('status', OrderStatus::Paid->value)
            ->pluck('id')
            ->all();

        if ($orderIds === []) {
            return ['lines' => [], 'total' => 0];
        }

        $sums = [];

        foreach (OrderLine::query()->whereIn('order_id', $orderIds)->orderBy('id')->get() as $line) {
            $key = $line->menu_item_id."\0".$line->name;
            $sums[$key] ??= ['menuItemId' => $line->menu_item_id, 'name' => $line->name, 'quantity' => 0];
            $sums[$key]['quantity'] += $line->quantity;
        }

        $sums = array_values($sums);
        usort($sums, static fn (array $a, array $b): int => [$b['quantity'], $a['menuItemId']] <=> [$a['quantity'], $b['menuItemId']]);

        return [
            'lines' => array_map(static fn (array $sum): array => ['name' => $sum['name'], 'quantity' => $sum['quantity']], $sums),
            'total' => array_sum(array_column($sums, 'quantity')),
        ];
    }

    /**
     * JST の日付（'Y-m-d'）を「12/3（木）」の形にする。
     */
    private static function dateLabel(string $date): string
    {
        [, $month, $day] = explode('-', $date);

        return (int) $month.'/'.(int) $day.'（'.self::WEEKDAYS[JstDate::isoWeekdayOf($date)].'）';
    }

    /**
     * 時刻を JST の「12/2（水）11:45」の形にする。
     */
    private static function dateTimeLabel(DateTimeInterface $instant): string
    {
        return self::dateLabel(JstDate::dateOf($instant)).substr(JstDate::dateTimeOf($instant), 11);
    }

    /**
     * 今日（JST の 'Y-m-d'）から、その日まで何日か。
     */
    private static function daysFrom(string $today, string $date): int
    {
        return (int) JstDate::startOfDay($today)->diff(JstDate::startOfDay($date))->days;
    }
}
