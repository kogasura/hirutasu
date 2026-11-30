<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\ClosureHolidaysRequest;
use App\Http\Requests\Kitchen\ClosureIndexRequest;
use App\Http\Requests\Kitchen\ClosureToggleRequest;
use App\Services\Kitchen\ClosureCalendar;
use App\Services\Kitchen\ClosureRefused;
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
    public function index(ClosureIndexRequest $request, KitchenContext $context, ClosureCalendar $calendar): View
    {
        $month = $request->month();
        $days = $calendar->days($context->kitchen(), $month);
        $first = new DateTimeImmutable($month.'-01');
        // まとめて入れる口は、この先の祝日のうち、まだ休業日でない日がある月だけに出す
        $canAddHolidays = array_filter($days, static fn (array $day): bool => $day['holiday'] !== null && ! $day['past'] && ! $day['closed']) !== [];

        return view('kitchen.closures', [
            'heading' => $first->format('Y年n月'),
            'month' => $month,
            'days' => $days,
            'canAddHolidays' => $canAddHolidays,
            // 口が無い月でも、まとめて入れた知らせは見出しの下に出す（口の下の知らせは <x-action-form> が出す）
            'holidaysNotice' => $canAddHolidays ? null : self::holidaysNotice($request->session()->get('notice')),
            // 祝日の表に無い年の月は、祝日が無いのか分からないことを出す
            'holidaysKnown' => ClosureCalendar::holidays($month) !== null,
            'prevMonth' => $month > ClosureCalendar::firstMonth() ? ClosureCalendar::shiftMonth($month, -1) : null,
            'nextMonth' => $month < ClosureCalendar::lastMonth() ? ClosureCalendar::shiftMonth($month, 1) : null,
            'shopName' => $context->kitchen()->name,
        ]);
    }

    /**
     * 1 日を休業日にする・外す。日の下に知らせと「取り消す」（前の形に戻す）を出す。
     * もうその形だった（古いタブ・押し直し）ときは、前の形が分からないので「取り消す」を出さない。
     * PAID か PENDING の注文がある日は休業日にせず、断る文を出す（D-45・A-17）。
     */
    public function toggle(ClosureToggleRequest $request, KitchenContext $context, ClosureCalendar $calendar): RedirectResponse
    {
        $date = $request->closureDate();
        $closed = $request->closed();
        $label = (new DateTimeImmutable($date))->format('n月j日');
        $back = redirect()->route('kitchen.closures', ['month' => substr($date, 0, 7)]);

        try {
            $changed = $calendar->setClosed($context->account(), $date, $closed);
        } catch (ClosureRefused) {
            return $back->with('notice', [
                'for' => 'closure-'.$date,
                'text' => $label.'は注文があるので休業日にできません',
                'undo' => null,
                'tone' => 'alert',
            ]);
        }

        return $back->with('notice', [
            // 月表の <x-toggle-form> の notice と同じ名前
            'for' => 'closure-'.$date,
            'text' => $label.($closed ? 'を休業日にしました' : 'を営業日に戻しました'),
            'undo' => $changed ? route('kitchen.closures.toggle', ['date' => $date, 'closed' => $closed ? 0 : 1]) : null,
            'tone' => $closed ? 'quiet' : 'ok',
        ]);
    }

    /**
     * その月の祝日をまとめて休業日にする。押し直しても増えない。
     * 注文のある日は飛ばして残りを入れ、飛ばした日の数を知らせる（D-45・A-17）。
     */
    public function holidays(ClosureHolidaysRequest $request, KitchenContext $context, ClosureCalendar $calendar): RedirectResponse
    {
        $month = $request->month();
        ['added' => $count, 'skipped' => $skipped] = $calendar->addHolidays($context->account(), $month);
        $skippedText = '注文のある '.$skipped.' 日は休業日にできません';
        // 0 日のときは、注文のある日を飛ばしたか、もう全部休業日か、この先の祝日が無い（過ぎた・祝日の無い月を古いタブから送った）かで文を分ける
        $text = match (true) {
            $count > 0 && $skipped > 0 => '祝日を '.$count.' 日、休業日にしました。'.$skippedText,
            $count > 0 => '祝日を '.$count.' 日、休業日にしました',
            $skipped > 0 => $skippedText,
            ClosureCalendar::upcomingHolidays($month) === [] => 'この月に、これからの祝日はありません',
            default => 'この月の祝日は、もう休業日です',
        };

        return redirect()->route('kitchen.closures', ['month' => $month])->with('notice', [
            // 月表の祝日の form の notice と同じ名前
            'for' => 'closure-holidays',
            'text' => $text,
            'undo' => null,
            'tone' => match (true) {
                $count > 0 => 'ok',
                $skipped > 0 => 'alert',
                default => 'quiet',
            },
        ]);
    }

    /**
     * session の知らせのうち、祝日をまとめて入れた物（字と色）。ほかの知らせなら null。形は <x-action-form> と同じ。
     *
     * @return array{text: string, tone: 'ok'|'quiet'|'alert'}|null
     */
    private static function holidaysNotice(mixed $flash): ?array
    {
        if (! is_array($flash) || ($flash['for'] ?? null) !== 'closure-holidays' || ! is_string($flash['text'] ?? null)) {
            return null;
        }

        $tone = $flash['tone'] ?? 'ok';

        return [
            'text' => $flash['text'],
            'tone' => in_array($tone, ['ok', 'quiet', 'alert'], true) ? $tone : 'ok',
        ];
    }
}
