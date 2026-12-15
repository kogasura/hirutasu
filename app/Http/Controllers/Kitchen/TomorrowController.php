<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Text\JpText;
use App\Http\Controllers\Controller;
use App\Services\Kitchen\DayCounts;
use App\Services\Kitchen\DayProgress;
use App\Services\Kitchen\DaySites;
use App\Services\Kitchen\TomorrowItems;
use App\Support\Kitchen\KitchenContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;

/**
 * 弁当屋の「明日」（設計書 §13-2・K-10・D-52）。下のナビの 2 番目。読むだけで、何も書かない。
 * 次のお弁当の日（今日より後の最初のお弁当の日。締切の後も出す）と、その日の締切・支払い済みの数を読むだけで出す。
 * 掲載中でない店は、払い済みの注文がある最初の日を字を添えて出し、無ければ DayCounts::unlistedNotice の字だけを出す。
 * その下に「品目ごと」の行（TomorrowItems・D-65）。品名・休みの札・1 日の上限と残り・いまの数（次のお弁当の日があるとき）。
 * いちばん下に、配達先ごとの内訳（DaySites・注文があるときだけ）を出す。
 * 上限はここでは直さない（メニューの品目の画面で直す）。進み具合の操作は ProgressController。
 */
final class TomorrowController extends Controller
{
    public function __invoke(KitchenContext $context, DayCounts $counts): View
    {
        $kitchen = $context->kitchen();
        $unlisted = DayCounts::unlistedNotice($kitchen);
        $now = CarbonImmutable::now('UTC');
        $day = $counts->next($kitchen, $now);

        return view('kitchen.tomorrow', [
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
            // 掲載中なら $unlisted は null（日が無ければ「まだありません」）
            'unlisted' => $day === null ? $unlisted : null,
            'day' => $day,
            'items' => TomorrowItems::of($kitchen, $day, $now),
            'sites' => $day === null ? [] : DaySites::of($day['date']),
            'progress' => $day === null ? null : DayProgress::of($day['date'], $now),
        ]);
    }
}
