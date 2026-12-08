<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\ServiceDay\CutoffLabel;
use App\Domain\ServiceDay\CutoffPolicy;
use App\Domain\ServiceDay\CutoffRule;
use App\Domain\Text\JpText;
use App\Domain\Time\JstDate;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\CutoffRequest;
use App\Services\Kitchen\KitchenCutoff;
use App\Support\Kitchen\KitchenContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * 締切を編集する（D-67・計画 docs/plan/shop-cutoff.md の C-5・C-6・C-8）。お店の画面の「注文の締切」のカードの「編集する」から開く。
 * 「当日」「前日」「2 日前」と、6:00〜20:00 の 30 分ごとの時刻を選んで保存する（PUT・PRG）。
 * 次のお弁当の日に注文（PAID か PENDING）があれば、その日の締切は保存しても変わらない（C-4）ので、下の字はその日の今の締切のまま出す。保存するとお店の画面へ戻り、カードに「保存しました」を出す。
 */
final class CutoffController extends Controller
{
    public function edit(KitchenContext $context): View
    {
        $kitchen = $context->kitchen();
        $now = CarbonImmutable::now('UTC');
        $next = KitchenCutoff::nextServiceDay($kitchen, $now);
        $date = $next['date'] ?? null;
        $row = $next['row'] ?? null;
        $days = range(CutoffRule::MIN_DAYS_BEFORE, CutoffRule::MAX_DAYS_BEFORE);
        $minutes = range(CutoffRule::MIN_MINUTE, CutoffRule::MAX_MINUTE, CutoffRule::MINUTE_STEP);

        return view('kitchen.shop-cutoff', [
            'rule' => $kitchen->cutoffRule(),
            // 何日前の選び（値 => 字と、次のお弁当の日のその日前の日付〔無ければ null〕）
            'dayOptions' => array_combine($days, array_map(static fn (int $day): array => [
                'label' => CutoffLabel::day($day),
                'date' => $date === null ? null : CutoffLabel::cutoffDate($date, $day),
            ], $days)),
            // 時刻の選び（分 => 「12:00」）
            'timeOptions' => array_combine($minutes, array_map(CutoffLabel::time(...), $minutes)),
            'lead' => $date === null ? null : CutoffLabel::lead(JstDate::dateOf($now), $date),
            // 次のお弁当の日の今の締切の字（行がある日は行の締切・C-3）
            'until' => $date === null ? null : CutoffLabel::until(JstDate::dateOf($now), $date, $row->cutoffAt ?? CutoffPolicy::cutoffAt($date, $kitchen->cutoffRule())),
            // その日の行を保存で焼き直さない（PAID か PENDING の注文がある・OPEN でない）なら、選んでも下の字を変えない
            'untilFixed' => $row !== null && KitchenCutoff::keepsCutoff($row),
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
        ]);
    }

    public function update(CutoffRequest $request, KitchenContext $context, KitchenCutoff $cutoff): RedirectResponse
    {
        $cutoff->save($context->kitchen(), $context->account(), $request->rule());

        return redirect()->route('kitchen.shop')->with('notice', [
            'for' => 'cutoff',
            'text' => '保存しました',
            'undo' => null,
            'tone' => 'ok',
        ]);
    }
}
