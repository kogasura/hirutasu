<?php

declare(strict_types=1);

namespace App\Services\Guest;

use App\Domain\Order\SalePrice;
use App\Domain\ServiceDay\AcceptingServiceDay;
use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\Scopes\KitchenScope;
use App\Models\Site;
use App\Services\Order\AcceptingDays;
use App\Support\Database\UnscopedAccess;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * 注文者のメニュー（G-01 の中身・設計書 §13-2・§6-5・M3 の計画 PR-7b）。
 * 入口（GuestAccess）で開けると決まった QR の店と現場について、受付中のお弁当の日・選んだ日の品目・売値・写真の URL を組む。
 *
 * - 受付中の日は AcceptingDays（ServiceCalendar・注文の作成と同じ判定）で決める（営業する曜日・休業日・作り済みの日の締切と status・PAID か PENDING の注文の有無）。近い順に 5 件。
 * - 品目は、その店の休みでない品目（消した品目は SoftDeletes の既定の scope で外れる）。並びは並び順 → id。どの日も同じ品目。
 *   日替わりの枠の印（is_daily）は見ず、ふつうの品目として品目の名前で出す（日替わりは一旦なくした・D-53）。
 * - 日の選択肢は、出す品目が 1 つ以上あるときだけ出す。
 * - 選ぶ日は、受付中の日のどれかと同じときだけ受ける（品目が無くても受け、空の画面にする・古いリンク）。
 *   違う・無いときは近い日（形の違う字も同じ）。品目が無ければ、受付中の日が無いときと同じ空の画面。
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
        $accepting = AcceptingDays::of($kitchen, $now)['accepting'];

        $items = $accepting === [] ? [] : $this->items($kitchen, $site);
        // 品目はどの日も同じなので、品目が無ければ日の選択肢を出さない
        $listedDays = $items === [] ? [] : $accepting;

        $selected = array_find($accepting, fn (AcceptingServiceDay $day): bool => $day->serviceDate === $requestedDate) ?? $listedDays[0] ?? null;

        if ($selected === null) {
            return ['days' => [], 'day' => null, 'items' => []];
        }

        $days = array_map(fn (AcceptingServiceDay $day): array => [
            'date' => $day->serviceDate,
            'label' => self::dateLabel($day->serviceDate),
            'current' => $day === $selected,
        ], $listedDays);

        return [
            'days' => $days,
            'day' => [
                'date' => $selected->serviceDate,
                'label' => self::dateLabel($selected->serviceDate),
                'when' => self::WHEN[self::daysFrom($today, $selected->serviceDate)] ?? null,
                'orderingEnds' => self::dateTimeLabel($selected->orderingEndsAt),
                'cancelableUntil' => self::dateTimeLabel($selected->cancelableUntil),
            ],
            'items' => $items,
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
     * 出す品目。
     *
     * @return list<array{id: int, name: string, price: int, photoUrl: string|null}>
     */
    private function items(Kitchen $kitchen, Site $site): array
    {
        return array_values(MenuItem::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $kitchen->id)
            ->where('is_resting', false)
            ->with(['image' => fn (HasOne $query): HasOne => $query->withoutGlobalScope(KitchenScope::class)->whereNull('disabled_at')])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (MenuItem $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'price' => SalePrice::of($item->unit_price, $site->markup),
                'photoUrl' => $item->image !== null ? route('public.photo', ['token' => $item->image->public_key]) : null,
            ])
            ->all());
    }

    /**
     * 今日（JST の 'Y-m-d'）から、その日まで何日か。
     */
    private static function daysFrom(string $today, string $date): int
    {
        return (int) JstDate::startOfDay($today)->diff(JstDate::startOfDay($date))->days;
    }
}
