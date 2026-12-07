<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Text\JpText;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\DayUpdateRequest;
use App\Http\Requests\Kitchen\HolidaysRequest;
use App\Services\Kitchen\ClosureCalendar;
use App\Services\Kitchen\ClosureRefused;
use App\Support\Kitchen\KitchenContext;
use DateTimeImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/**
 * 1 日の画面（営業する／休む）と、祝日をまとめて休みにする口（設計書 §6-2 K-9・Q-04・§13-2・D-63）。
 * 書くのは ClosureCalendar。状態を変える操作は POST の後に、その日の画面かその月のお店の画面へ戻す（PRG）。
 * 日は今日から ClosureCalendar の最後の日まで。今日より前・範囲の外・無い日は 404。
 * PAID か PENDING の注文があるお弁当の日は休めないので、日の画面は切り替えの代わりにその旨を出す（D-45）。
 * 店の文脈は要求ごとに作り直すので、constructor では受けず、メソッドで受ける。
 */
final class DayController extends Controller
{
    public function show(string $date, KitchenContext $context, ClosureCalendar $calendar): View
    {
        abort_unless(ClosureCalendar::isEditable($date), 404);
        $kitchen = $context->kitchen();

        return view('kitchen.day', [
            'day' => $calendar->day($kitchen, $date),
            'month' => substr($date, 0, 7),
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
        ]);
    }

    /**
     * 1 日を営業にする・休みにする。切り替えの下に知らせと「取り消す」（前の形に戻す）を出す。
     * もうその形だった（古いタブ・押し直し）ときは、前の形が分からないので「取り消す」を出さない。
     * PAID か PENDING の注文がある日は休みにせず、断る文を出す（D-45・A-17）。
     * 毎週は休みの曜日で、注文が残るので受付を続けている日（例外の行は無い）も、休みにはできないので断る。
     */
    public function update(DayUpdateRequest $request, string $date, KitchenContext $context, ClosureCalendar $calendar): RedirectResponse
    {
        abort_unless(ClosureCalendar::isEditable($date), 404);
        $open = $request->open();
        $label = (new DateTimeImmutable($date))->format('n月j日');
        $back = redirect()->route('kitchen.shop.day', ['date' => $date]);

        $refused = [
            'for' => 'day',
            'text' => $label.'は注文があるので休業日にできません',
            'undo' => null,
            'tone' => 'alert',
        ];

        try {
            $changed = $calendar->setDay($context->account(), $date, $open);
        } catch (InvalidArgumentException) {
            // 確かめた後に 0:00（JST）を過ぎて、その日が今日より前になった
            abort(404);
        } catch (ClosureRefused) {
            return $back->with('notice', $refused);
        }

        // 毎週の決まりではもう休みでも、注文が残る日は受付を続けている（D-45）。「休みにしました」とは出さない
        if (! $open && ! $changed && $calendar->day($context->kitchen(), $date)['open']) {
            return $back->with('notice', $refused);
        }

        return $back->with('notice', [
            // 日の画面の <x-toggle-form> の notice と同じ名前
            'for' => 'day',
            'text' => $label.($open ? 'を営業日にしました' : 'を休みにしました'),
            'undo' => $changed ? route('kitchen.shop.day.update', ['date' => $date, 'open' => $open ? 0 : 1]) : null,
            'tone' => $open ? 'ok' : 'quiet',
        ]);
    }

    /**
     * その月の祝日をまとめて休みにする。押し直しても増えない。
     * 注文のある日は飛ばして残りを入れ、飛ばした日の数を知らせる（D-45・A-17）。
     */
    public function holidays(HolidaysRequest $request, KitchenContext $context, ClosureCalendar $calendar): RedirectResponse
    {
        $month = $request->month();
        ['added' => $count, 'skipped' => $skipped] = $calendar->addHolidays($context->account(), $month);
        $skippedText = '注文のある '.$skipped.' 日は休業日にできません';
        // 0 日のときは、注文のある日を飛ばしたか、もう全部休みか、この先の祝日が無い（過ぎた・祝日の無い月を古いタブから送った）かで文を分ける
        [$text, $tone] = match (true) {
            $count > 0 && $skipped > 0 => ['祝日を '.$count.' 日、休業日にしました。'.$skippedText, 'ok'],
            $count > 0 => ['祝日を '.$count.' 日、休業日にしました', 'ok'],
            $skipped > 0 => [$skippedText, 'alert'],
            ClosureCalendar::upcomingHolidays($month) === [] => ['この月に、これからの祝日はありません', 'quiet'],
            default => ['この月の祝日は、もう休業日です', 'quiet'],
        };

        return redirect()->route('kitchen.shop', ['month' => $month])->with('notice', [
            // お店の画面の祝日の form の notice と同じ名前
            'for' => 'holidays',
            'text' => $text,
            'undo' => null,
            'tone' => $tone,
        ]);
    }
}
