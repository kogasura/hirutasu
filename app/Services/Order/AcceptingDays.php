<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Domain\Order\OrderStatus;
use App\Domain\ServiceDay\AcceptingServiceDay;
use App\Domain\ServiceDay\CreatedServiceDay;
use App\Domain\ServiceDay\ServiceCalendar;
use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\KitchenClosure;
use App\Models\Order;
use App\Models\Scopes\KitchenScope;
use App\Models\ServiceDay;
use App\Support\Database\UnscopedAccess;
use Carbon\CarbonImmutable;
use DateInterval;
use Illuminate\Database\Eloquent\Builder;

/**
 * 店の受付中のお弁当の日を、DB の行から ServiceCalendar に渡して決める（設計書 §6-5・D-45）。
 * 注文者のメニュー（GuestMenu）と注文の作成（OrderPlacement）が同じ判定を使い、メニューに出る日と注文を受ける日を食い違わせない。
 * 生きている注文（PAID か PENDING）の数え方は serviceDayIdsWithLiveOrders の 1 か所（日ごとの例外の ClosureCalendar も使う）。
 * 全部の表を、渡した店の id で絞る（店の id は入力で受けない）。
 */
#[UnscopedAccess(reason: '公開の経路は店の文脈を張らず、QR の行から決まった店の id で絞って引く（§11-2 の 3・計画 A-4）')]
final class AcceptingDays
{
    /**
     * 受付中の日（近い順・ServiceCalendar）と、今日から探す範囲の作り済みのお弁当の日（日付 => 値）と日ごとの例外（JST の 'Y-m-d' => 営業するか・D-63）。
     *
     * @return array{accepting: list<AcceptingServiceDay>, created: array<string, CreatedServiceDay>, exceptions: array<string, bool>}
     */
    public static function of(Kitchen $kitchen, CarbonImmutable $now): array
    {
        $today = JstDate::dateOf($now);
        $until = JstDate::dateOf(JstDate::startOfDay($today)->add(new DateInterval('P'.ServiceCalendar::SEARCH_DAYS.'D')));
        $created = self::createdDays($kitchen->id, $today, $until);
        $exceptions = self::exceptions($kitchen->id, $today, $until);

        return [
            'accepting' => ServiceCalendar::acceptingDays(
                $now,
                $kitchen->business_weekdays,
                $exceptions,
                array_values($created),
                $kitchen->cutoffRule(),
            ),
            'created' => $created,
            'exceptions' => $exceptions,
        ];
    }

    /**
     * 渡したお弁当の日のうち、PAID か PENDING の注文がある日の id。注文は渡した問い合わせ（店で絞った物）から数える。
     *
     * @param  Builder<Order>  $orders  店で絞った注文の問い合わせ
     * @param  list<int>  $serviceDayIds
     * @return list<int>
     */
    public static function serviceDayIdsWithLiveOrders(Builder $orders, array $serviceDayIds): array
    {
        if ($serviceDayIds === []) {
            return [];
        }

        return array_values($orders
            ->whereIn('service_day_id', $serviceDayIds)
            ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Pending->value])
            ->distinct()
            ->get(['service_day_id'])
            ->map(static fn (Order $order): int => $order->service_day_id)
            ->all());
    }

    /**
     * 今日から探す範囲の日ごとの例外（JST の 'Y-m-d' => 営業するか）。
     *
     * @return array<string, bool>
     */
    private static function exceptions(int $kitchenId, string $today, string $until): array
    {
        $exceptions = [];

        foreach (KitchenClosure::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $kitchenId)
            ->where('date', '>=', $today)
            ->where('date', '<', $until)
            ->get() as $row) {
            $exceptions[JstDate::dateOf($row->date)] = $row->is_open;
        }

        return $exceptions;
    }

    /**
     * 今日から探す範囲の作り済みのお弁当の日と、それぞれの日に PAID か PENDING の注文があるか（日付 => 値）。
     *
     * @return array<string, CreatedServiceDay>
     */
    private static function createdDays(int $kitchenId, string $today, string $until): array
    {
        $rows = ServiceDay::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $kitchenId)
            ->where('service_date', '>=', $today)
            ->where('service_date', '<', $until)
            ->get();

        $withOrders = array_flip(self::serviceDayIdsWithLiveOrders(
            Order::query()->withoutGlobalScope(KitchenScope::class)->where('kitchen_id', $kitchenId),
            array_values($rows->map(static fn (ServiceDay $day): int => $day->id)->all()),
        ));

        $created = [];

        foreach ($rows as $day) {
            $date = JstDate::dateOf($day->service_date);
            $created[$date] = new CreatedServiceDay(
                serviceDate: $date,
                cutoffAt: $day->cutoff_at,
                status: $day->status->value,
                hasPaidOrPendingOrders: isset($withOrders[$day->id]),
            );
        }

        return $created;
    }
}
