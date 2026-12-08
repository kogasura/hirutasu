<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\ServiceDay\CutoffLabel;
use App\Domain\ServiceDay\CutoffPolicy;
use App\Domain\Text\JpText;
use App\Domain\Time\JstDate;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\ShopMonthRequest;
use App\Http\Requests\Kitchen\ShopRequest;
use App\Services\Kitchen\ClosureCalendar;
use App\Services\Kitchen\KitchenCutoff;
use App\Services\Kitchen\ShopProfile;
use App\Support\Kitchen\KitchenContext;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * お店（設計書 §13-2・§6-2 K-3・K-9・D-63・D-67）。いちばん上に営業日のカレンダー、その下に注文の締切とお店の情報（どちらも見せるだけ）。
 * 締切は「編集する」から開く画面（CutoffController）で直す。
 * お店の情報は「編集する」から開く画面（edit）で直し、保存（update）でお店の画面へ戻る。
 * カレンダーの日は日の画面（DayController）へ、毎週の休みは WeekdayController へ移る。
 * いまのお店（状態・公開・公開の切り替え）と運営の連絡先は D-62 で外した。始める入口は今日の画面の帯（/kitchen/start）。
 */
final class ShopController extends Controller
{
    public function show(ShopMonthRequest $request, KitchenContext $context, ClosureCalendar $calendar): View
    {
        $kitchen = $context->kitchen();
        $month = $request->month();
        $days = $calendar->days($kitchen, $month);
        // まとめて休みにする口は、この先の祝日のうち、毎週の決まりで営業で、まだ臨時休業でない日がある月だけに出す（ClosureCalendar::addHolidays と同じ日）
        $canAddHolidays = array_filter($days, static fn (array $day): bool => $day['holiday'] !== null && ! $day['past'] && $day['weeklyOpen'] && ! $day['exception']) !== [];
        $now = CarbonImmutable::now('UTC');
        $next = KitchenCutoff::nextServiceDay($kitchen, $now);

        return view('kitchen.shop', [
            'kitchen' => $kitchen,
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
            'month' => $month,
            'monthHeading' => (new DateTimeImmutable($month.'-01'))->format('Y年n月'),
            'weeks' => self::weeks($days),
            'today' => ClosureCalendar::today(),
            'holidays' => array_values(array_map(
                static fn (array $day): array => ['label' => (new DateTimeImmutable($day['date']))->format('n/j'), 'name' => (string) $day['holiday']],
                array_filter($days, static fn (array $day): bool => $day['holiday'] !== null),
            )),
            // 祝日の表に無い年の月は、祝日が無いのか分からないことを出す
            'holidaysKnown' => ClosureCalendar::holidays($month) !== null,
            'canAddHolidays' => $canAddHolidays,
            // 印（•）の説明は、その月に印の付くマス（今日から先の例外の日）があるときだけ出す
            'marked' => array_filter($days, static fn (array $day): bool => $day['exception'] && ! $day['past']) !== [],
            'prevMonth' => $month > ClosureCalendar::firstMonth() ? ClosureCalendar::shiftMonth($month, -1) : null,
            'nextMonth' => $month < ClosureCalendar::lastMonth() ? ClosureCalendar::shiftMonth($month, 1) : null,
            // 注文の締切のカード（C-8）。決まりの字と、次のお弁当の日の締切の字（お弁当の日が無ければ null）。行がある日は行の締切（C-3）
            'cutoffRule' => CutoffLabel::rule($kitchen->cutoffRule()),
            'cutoffUntil' => $next === null ? null : CutoffLabel::until(
                JstDate::dateOf($now),
                $next['date'],
                $next['row']->cutoffAt ?? CutoffPolicy::cutoffAt($next['date'], $kitchen->cutoffRule()),
            ),
        ]);
    }

    public function edit(KitchenContext $context): View
    {
        $kitchen = $context->kitchen();

        return view('kitchen.shop-edit', [
            'kitchen' => $kitchen,
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
        ]);
    }

    public function update(ShopRequest $request, KitchenContext $context, ShopProfile $profile): RedirectResponse
    {
        $profile->save($context->kitchen(), $context->account(), $request->profile());

        return redirect()->route('kitchen.shop')->with('notice', [
            'for' => 'shop',
            'text' => '保存しました',
            'undo' => null,
            'tone' => 'ok',
        ]);
    }

    /**
     * 前の休業日の画面（/kitchen/closures・D-63 で廃止）。古いブックマークのために、同じ月のお店の画面へ移す。
     * 月の形と範囲はお店の画面（ShopMonthRequest）が確かめる。
     */
    public function closures(Request $request): RedirectResponse
    {
        $month = $request->query('month');

        return redirect()->route('kitchen.shop', is_string($month) ? ['month' => $month] : [], 301);
    }

    /**
     * カレンダーの週（月曜から日曜の 7 マス）。月の前と後の空きのマスは null。
     *
     * @param  list<array{date: string, label: string, open: bool, weeklyOpen: bool, exception: bool, hasOrders: bool, holiday: string|null, past: bool}>  $days
     * @return list<list<array{date: string, label: string, open: bool, weeklyOpen: bool, exception: bool, hasOrders: bool, holiday: string|null, past: bool}|null>>
     */
    private static function weeks(array $days): array
    {
        $cells = array_fill(0, JstDate::isoWeekdayOf($days[0]['date']) - 1, null);
        array_push($cells, ...$days);
        $cells = array_pad($cells, (int) ceil(count($cells) / 7) * 7, null);

        return array_chunk($cells, 7);
    }
}
