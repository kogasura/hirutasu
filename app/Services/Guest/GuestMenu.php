<?php

declare(strict_types=1);

namespace App\Services\Guest;

use App\Domain\Order\SalePrice;
use App\Domain\ServiceDay\AcceptingServiceDay;
use App\Domain\ServiceDay\CreatedServiceDay;
use App\Domain\ServiceDay\ServiceCalendar;
use App\Domain\Time\JstDate;
use App\Models\DailyMenu;
use App\Models\Kitchen;
use App\Models\KitchenClosure;
use App\Models\MenuItem;
use App\Models\Scopes\KitchenScope;
use App\Models\ServiceDay;
use App\Models\Site;
use App\Support\Database\UnscopedAccess;
use Carbon\CarbonImmutable;
use DateInterval;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * 注文者のメニュー（G-01 の中身・設計書 §13-2・§6-5・M3 の計画 PR-7b）。
 * 入口（GuestAccess）で開けると決まった QR の店と現場について、受付中のお弁当の日・選んだ日の品目・売値・写真の URL を組む。
 *
 * - 受付中の日は ServiceCalendar で決める（営業する曜日・休業日・作り済みの日の締切と status）。近い順に 5 件。
 * - 選ぶ日は、受付中の日のどれかと同じときだけ受ける。違う・無いときは近い日（形の違う字も同じ）。
 * - 品目は、その店の休みでない品目（消した品目は SoftDeletes の既定の scope で外れる）。並びは並び順 → id。
 * - 日替わりの枠は、選んだ日の品名がある枠だけを出し、品名はその日の品名にする。
 * - 売値は店の価格＋現場の加算額（SalePrice）。写真は止めていない写真だけ（配信の URL）。
 * - 店の id は入力で受けない。全部の表を、QR の行から決まった店の id で絞る。
 */
#[UnscopedAccess(reason: '公開の経路は店の文脈を張らず、QR の行から決まった店の id で絞って引く（§11-2 の 3）')]
final class GuestMenu
{
    /** 曜日の字（ISO の番号 → 字） */
    private const array WEEKDAYS = [1 => '月', 2 => '火', 3 => '水', 4 => '木', 5 => '金', 6 => '土', 7 => '日'];

    /** 今日から何日先かの呼び方（無い日は出さない） */
    private const array WHEN = [1 => '明日', 2 => 'あさって'];

    /**
     * @return array{
     *     days: list<array{date: string, label: string, current: bool}>,
     *     day: array{date: string, label: string, when: string|null, orderingEnds: string, cancelableUntil: string}|null,
     *     items: list<array{id: int, name: string, price: int, photoUrl: string|null}>,
     * }
     */
    public function build(Kitchen $kitchen, Site $site, CarbonImmutable $now, ?string $requestedDate): array
    {
        $today = JstDate::dateOf($now);
        $until = JstDate::dateOf(JstDate::startOfDay($today)->add(new DateInterval('P'.ServiceCalendar::SEARCH_DAYS.'D')));

        $accepting = ServiceCalendar::acceptingDays(
            $now,
            $kitchen->business_weekdays,
            $this->closedDates($kitchen, $today, $until),
            $this->createdDays($kitchen, $today, $until),
        );

        if ($accepting === []) {
            return ['days' => [], 'day' => null, 'items' => []];
        }

        $selected = $accepting[0];

        foreach ($accepting as $day) {
            if ($day->serviceDate === $requestedDate) {
                $selected = $day;
            }
        }

        $days = array_map(fn (AcceptingServiceDay $day): array => [
            'date' => $day->serviceDate,
            'label' => self::dateLabel($day->serviceDate),
            'current' => $day === $selected,
        ], $accepting);

        return [
            'days' => $days,
            'day' => [
                'date' => $selected->serviceDate,
                'label' => self::dateLabel($selected->serviceDate),
                'when' => self::WHEN[self::daysFrom($today, $selected->serviceDate)] ?? null,
                'orderingEnds' => self::dateTimeLabel($selected->orderingEndsAt),
                'cancelableUntil' => self::dateTimeLabel($selected->cancelableUntil),
            ],
            'items' => $this->items($kitchen, $site, $selected->serviceDate),
        ];
    }

    /**
     * JST の日付（'Y-m-d'）を「12/3（木）」の形にする。
     */
    public static function dateLabel(string $date): string
    {
        [, $month, $day] = explode('-', $date);

        return (int) $month.'/'.(int) $day.'（'.self::WEEKDAYS[JstDate::isoWeekdayOf($date)].'）';
    }

    /**
     * 時刻を JST の「12/2（水）11:45」の形にする。
     */
    public static function dateTimeLabel(DateTimeInterface $instant): string
    {
        return self::dateLabel(JstDate::dateOf($instant)).substr(JstDate::dateTimeOf($instant), 11);
    }

    /**
     * 今日から探す範囲の休業日（JST の 'Y-m-d'）。
     *
     * @return list<string>
     */
    private function closedDates(Kitchen $kitchen, string $today, string $until): array
    {
        return array_values(KitchenClosure::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $kitchen->id)
            ->where('date', '>=', $today)
            ->where('date', '<', $until)
            ->get()
            ->map(fn (KitchenClosure $closure): string => JstDate::dateOf($closure->date))
            ->all());
    }

    /**
     * 今日から探す範囲の作り済みのお弁当の日。
     *
     * @return list<CreatedServiceDay>
     */
    private function createdDays(Kitchen $kitchen, string $today, string $until): array
    {
        return array_values(ServiceDay::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $kitchen->id)
            ->where('service_date', '>=', $today)
            ->where('service_date', '<', $until)
            ->get()
            ->map(fn (ServiceDay $day): CreatedServiceDay => new CreatedServiceDay(
                serviceDate: JstDate::dateOf($day->service_date),
                cutoffAt: $day->cutoff_at,
                status: $day->status->value,
            ))
            ->all());
    }

    /**
     * 選んだ日に出す品目。
     *
     * @return list<array{id: int, name: string, price: int, photoUrl: string|null}>
     */
    private function items(Kitchen $kitchen, Site $site, string $serviceDate): array
    {
        $dailyNames = DailyMenu::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $kitchen->id)
            ->where('service_date', $serviceDate)
            ->get()
            ->mapWithKeys(fn (DailyMenu $daily): array => [$daily->menu_item_id => $daily->name])
            ->all();

        $menuItems = MenuItem::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $kitchen->id)
            ->where('is_resting', false)
            ->with(['image' => fn (HasOne $query): HasOne => $query->withoutGlobalScope(KitchenScope::class)->whereNull('disabled_at')])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $items = [];

        foreach ($menuItems as $item) {
            $name = $item->is_daily ? ($dailyNames[$item->id] ?? '') : $item->name;

            if ($name === '') {
                continue;
            }

            $items[] = [
                'id' => $item->id,
                'name' => $name,
                'price' => SalePrice::of($item->unit_price, $site->markup),
                'photoUrl' => $item->image !== null ? route('public.photo', ['token' => $item->image->public_key]) : null,
            ];
        }

        return $items;
    }

    /**
     * 今日（JST の 'Y-m-d'）から、その日まで何日か。
     */
    private static function daysFrom(string $today, string $date): int
    {
        return (int) JstDate::startOfDay($today)->diff(JstDate::startOfDay($date))->days;
    }
}
