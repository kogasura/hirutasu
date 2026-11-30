<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\ClosureMonthRequest;
use App\Services\Kitchen\ClosureCalendar;
use App\Support\Kitchen\KitchenContext;
use DateTimeImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * 休業日の月表・1 日の切り替え・祝日をまとめて休業日にする（設計書 §6-2 K-9・Q-04・§13-2）。
 * 書くのは ClosureCalendar。状態を変える操作は POST の後にその月の月表へ戻す（PRG）。
 * 店の文脈は要求ごとに作り直すので、constructor では受けず、メソッドで受ける。
 */
final class ClosureController extends Controller
{
    public function index(ClosureMonthRequest $request, KitchenContext $context, ClosureCalendar $calendar): View
    {
        $month = $request->month();
        $holidays = ClosureCalendar::holidays($month);
        $days = $calendar->days($context->kitchen(), $month, ClosureCalendar::today());
        $first = new DateTimeImmutable($month.'-01');

        return view('kitchen.closures', [
            'heading' => $first->format('Y年n月'),
            'month' => $month,
            'days' => $days,
            // まとめて入れる口は、この先の祝日がある月だけに出す
            'canAddHolidays' => $holidays !== null && array_filter($days, static fn (array $day): bool => $day['holiday'] !== null && ! $day['past']) !== [],
            'prevMonth' => $month > ClosureCalendar::firstMonth() ? ClosureCalendar::shiftMonth($month, -1) : null,
            'nextMonth' => $month < ClosureCalendar::lastMonth() ? ClosureCalendar::shiftMonth($month, 1) : null,
            'shopName' => $context->kitchen()->name,
        ]);
    }

    /**
     * 1 日を休業日にする・外す。日の下に知らせと「取り消す」（前の形に戻す）を出す。
     * もうその形だった（古いタブ・押し直し）ときは、前の形が分からないので「取り消す」を出さない。
     */
    public function toggle(ClosureMonthRequest $request, KitchenContext $context, ClosureCalendar $calendar): RedirectResponse
    {
        $date = $request->closureDate();
        $closed = $request->closed();
        $changed = $calendar->setClosed($context->account(), $date, $closed);
        $label = (new DateTimeImmutable($date))->format('n月j日');

        return redirect()->route('kitchen.closures', ['month' => substr($date, 0, 7)])->with('notice', [
            // 月表の <x-toggle-form> の notice と同じ名前
            'for' => 'closure-'.$date,
            'text' => $label.($closed ? 'を休業日にしました' : 'を営業日に戻しました'),
            'undo' => $changed ? route('kitchen.closures.toggle', ['date' => $date, 'closed' => $closed ? 0 : 1]) : null,
            'tone' => $closed ? 'quiet' : 'ok',
        ]);
    }

    /**
     * その月の祝日をまとめて休業日にする。押し直しても増えない。
     */
    public function holidays(ClosureMonthRequest $request, KitchenContext $context, ClosureCalendar $calendar): RedirectResponse
    {
        $month = $request->month();
        $count = $calendar->addHolidays($context->account(), $month, ClosureCalendar::today());

        return redirect()->route('kitchen.closures', ['month' => $month])->with('notice', [
            // 月表の祝日の form の notice と同じ名前
            'for' => 'closure-holidays',
            'text' => $count > 0 ? '祝日を '.$count.' 日、休業日にしました' : 'この月の祝日は、もう休業日です',
            'undo' => null,
            'tone' => $count > 0 ? 'ok' : 'quiet',
        ]);
    }
}
