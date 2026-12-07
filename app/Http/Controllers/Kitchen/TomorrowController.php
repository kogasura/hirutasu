<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Text\JpText;
use App\Http\Controllers\Controller;
use App\Models\MenuItem;
use App\Services\Kitchen\DayCounts;
use App\Support\Kitchen\KitchenContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;

/**
 * 弁当屋の「明日」（設計書 §13-2・K-10・D-52）。下のナビの 2 番目。
 * 次のお弁当の日（今日より後の最初のお弁当の日。締切の後も出す）と、その日の締切・受付終了・支払い済みの数を読むだけで出す。
 * 掲載中でない店は、払い済みの注文がある最初の日を字を添えて出し、無ければ DayCounts::unlistedNotice の字だけを出す。
 * 同じ画面に、品目ごとの「いまの数」と 1 日の上限の欄を並べる（K-10・D-65）。品目は消していない物を全部（休みも）、メニューの並び順で。
 * 上限は受付中の全部の日に効くので、次のお弁当の日が無くても・掲載中でない店でも、品目があれば欄を出す。保存は TomorrowLimitsController。
 * いまの数は次のお弁当の日の PAID の数（DayCounts::next の byItem）。次のお弁当の日が無ければ null（数を出さない）。
 * 「この数で作ります」などの操作は M4 で足す。
 */
final class TomorrowController extends Controller
{
    public function __invoke(KitchenContext $context, DayCounts $counts): View
    {
        $kitchen = $context->kitchen();
        $unlisted = DayCounts::unlistedNotice($kitchen);
        $day = $counts->next($kitchen, CarbonImmutable::now('UTC'));

        return view('kitchen.tomorrow', [
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
            // 掲載中なら $unlisted は null（日が無ければ「まだありません」）
            'unlisted' => $day === null ? $unlisted : null,
            'day' => $day,
            'limits' => MenuItem::query()->orderBy('sort_order')->orderBy('id')->get()
                ->map(static fn (MenuItem $item): array => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'resting' => $item->is_resting,
                    'count' => $day === null ? null : ($day['byItem'][$item->id] ?? 0),
                    'limit' => $item->daily_limit,
                ])->all(),
        ]);
    }
}
