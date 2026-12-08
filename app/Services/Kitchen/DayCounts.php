<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Order\OrderStatus;
use App\Domain\ServiceDay\CreatedServiceDay;
use App\Domain\ServiceDay\CutoffPolicy;
use App\Domain\ServiceDay\ServiceCalendar;
use App\Domain\Time\JstDate;
use App\Domain\Time\JstLabel;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ServiceDay;
use App\Services\Ops\KitchenDirectory;
use App\Services\Order\AcceptingDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * 弁当屋の「今日」と「明日」の画面に出す、お弁当の日と支払い済みの数（設計書 §13-2・K-10・D-52）。読むだけで、何も書かない。
 * 店の文脈の中で、文脈の店を渡して呼ぶ。お弁当の日・日ごとの例外・注文は文脈の店の物だけを引く（BelongsToKitchen の scope）。
 * 次のお弁当の日は、今日（JST）より後の最初のお弁当の日（ServiceCalendar::nextServiceDate）。締切の後の日も出す（締切の後は確定の数）。
 * 数えるのは PAID の注文の明細の数だけ（PENDING・EXPIRED・CANCELED は数えない）。
 * 掲載中でない店でも、公開していない店と止められている店は、払い済みの注文がある日だけを出し（作り忘れを防ぐ）、paidNotice の字を添える。
 * 始めた店は published_at をいつも持つ（D-62 の migration でそろえた）ので、公開していない APPROVED の店の分岐は今は守りのため。
 * 払い済みの注文が無いときと始める前の店は、お弁当の日と数を出さず、unlistedNotice の字を出す（today・next は null）。
 */
final class DayCounts
{
    /**
     * 掲載中でない店に、お弁当の日と数の代わりに出す字。掲載中（KitchenDirectory::isPublished）なら null。
     */
    public static function unlistedNotice(Kitchen $kitchen): ?string
    {
        if (KitchenDirectory::isPublished($kitchen)) {
            return null;
        }

        return match ($kitchen->status) {
            KitchenStatus::Suspended => 'お店は止められています',
            KitchenStatus::Approved => 'お店は掲載されていません',
            default => 'お店を始めると、ここに次のお弁当の日と数が出ます',
        };
    }

    /**
     * 掲載中でない店が払い済みの注文のある日を出すときに添える字。掲載中なら null。始める前などの店（注文が無い）も null で、日と数を出さない。
     */
    private static function paidNotice(Kitchen $kitchen): ?string
    {
        if (KitchenDirectory::isPublished($kitchen)) {
            return null;
        }

        return match ($kitchen->status) {
            KitchenStatus::Suspended => 'お店は止められていますが、払い済みの注文があります',
            KitchenStatus::Approved => 'お店は掲載されていませんが、払い済みの注文があります',
            default => null,
        };
    }

    /**
     * 今日（JST）がお弁当の日かと、今日の締切・支払い済みの数（合計と品目ごと）と、添える字（notice・掲載中なら null）。
     * 掲載中でない店は、今日に払い済みの注文が無ければ（始める前の店はいつも）null。
     * confirmed・cutoff・lines・byItem・total の決め方は next() と同じ（dayFigures）。
     *
     * @return array{date: string, label: string, isServiceDay: bool, confirmed: bool, cutoff: string, lines: list<array{menuItemId: int, name: string, quantity: int}>, byItem: array<int, int>, total: int, notice: string|null}|null
     */
    public function today(Kitchen $kitchen, CarbonImmutable $now): ?array
    {
        $date = JstDate::dateOf($now);
        $published = KitchenDirectory::isPublished($kitchen);
        $notice = self::paidNotice($kitchen);

        if (! $published && ($notice === null || ! self::paidLines($date)->exists())) {
            return null;
        }

        // 作り済みの日と生きている注文の有無・日ごとの例外は、注文者のメニューと同じ AcceptingDays の組み立て（今日を含む）
        $days = AcceptingDays::of($kitchen, $now);
        $created = $days['created'][$date] ?? null;

        return [
            ...self::dayFigures($kitchen, $date, $now, $created),
            'isServiceDay' => ServiceCalendar::isServiceDate($date, $kitchen->business_weekdays, $days['exceptions'][$date] ?? null, $created),
            'notice' => $notice,
        ];
    }

    /**
     * 次のお弁当の日（今日より後の最初のお弁当の日）と、その日の締切・支払い済みの数と、添える字（notice・掲載中なら null）。無ければ null。
     * 掲載中でない店は、払い済みの注文がある日だけを候補にする（始める前の店はいつも null）。
     * confirmed は締切を過ぎたか（締切ちょうどは確定の側）。締切の前は受付中の数、後は確定の数。決め方は dayFigures（today() と同じ）。
     *
     * @return array{date: string, label: string, when: string|null, confirmed: bool, cutoff: string, lines: list<array{menuItemId: int, name: string, quantity: int}>, byItem: array<int, int>, total: int, notice: string|null}|null
     */
    public function next(Kitchen $kitchen, CarbonImmutable $now): ?array
    {
        $today = JstDate::dateOf($now);
        $published = KitchenDirectory::isPublished($kitchen);
        $notice = self::paidNotice($kitchen);

        if (! $published && $notice === null) {
            return null;
        }

        $days = AcceptingDays::of($kitchen, $now);
        $date = ServiceCalendar::nextServiceDate(
            $today,
            $kitchen->business_weekdays,
            $days['exceptions'],
            array_values($days['created']),
            $published ? null : self::paidDatesAfter($today),
        );

        if ($date === null) {
            return null;
        }

        return [
            ...self::dayFigures($kitchen, $date, $now, $days['created'][$date] ?? null),
            'when' => JstLabel::when($today, $date),
            'notice' => $notice,
        ];
    }

    /**
     * その日（JST の 'Y-m-d'）の締切と支払い済みの数（today() と next() で同じ決め方にする）。
     * 締切は作り済みの日なら行の締切を正にし、行の無い日は店の決まりで出す（ServiceCalendar と同じ）。confirmed は締切を過ぎたか（締切ちょうどは確定の側）。
     * lines は品目（と注文の時の品名）ごとの明細で、消した品目の明細も入る。byItem は品目の id ごとの数（品名を直す前後の明細も 1 つに足す・D-65）。
     *
     * @return array{date: string, label: string, confirmed: bool, cutoff: string, lines: list<array{menuItemId: int, name: string, quantity: int}>, byItem: array<int, int>, total: int}
     */
    private static function dayFigures(Kitchen $kitchen, string $date, CarbonImmutable $now, ?CreatedServiceDay $created): array
    {
        $cutoffAt = $created === null ? CutoffPolicy::cutoffAt($date, $kitchen->cutoffRule()) : $created->cutoffAt;

        // 品目（と注文の時の品名）ごとに足し、数の多い順 → 品目の id → 最初の明細の順に並べる（画面では、消した品目の行の並びにだけ効く。生きている品目はメニューの並び順・TomorrowItems）
        $rows = self::paidLines($date)
            ->groupBy('menu_item_id', 'name')
            ->selectRaw('menu_item_id, name, SUM(quantity) AS quantity')
            ->orderByRaw('SUM(quantity) DESC')
            ->orderBy('menu_item_id')
            ->orderByRaw('MIN(id)')
            ->get();
        $lines = array_values($rows->map(static fn (OrderLine $line): array => ['menuItemId' => $line->menu_item_id, 'name' => $line->name, 'quantity' => $line->quantity])->all());
        $byItem = [];
        foreach ($rows as $row) {
            $byItem[$row->menu_item_id] = ($byItem[$row->menu_item_id] ?? 0) + $row->quantity;
        }

        return [
            'date' => $date,
            'label' => JstLabel::shortDate($date),
            'confirmed' => $now >= $cutoffAt,
            'cutoff' => JstLabel::shortDateTime($cutoffAt),
            'lines' => $lines,
            'byItem' => $byItem,
            'total' => array_sum(array_column($lines, 'quantity')),
        ];
    }

    /**
     * 今日（JST の 'Y-m-d'）より後で、PAID の注文があるお弁当の日（JST の 'Y-m-d'）。
     *
     * @return list<string>
     */
    private static function paidDatesAfter(string $today): array
    {
        return array_values(ServiceDay::query()
            ->where('service_date', '>', $today)
            ->whereIn('id', Order::query()->where('status', OrderStatus::Paid->value)->select('service_day_id'))
            ->get(['service_date'])
            ->map(static fn (ServiceDay $day): string => JstDate::dateOf($day->service_date))
            ->all());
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
