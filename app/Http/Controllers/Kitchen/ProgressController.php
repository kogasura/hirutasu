<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Time\JstDate;
use App\Http\Controllers\Controller;
use App\Services\Kitchen\DayProgress;
use App\Services\Kitchen\DaySites;
use App\Services\Kitchen\ProgressRefused;
use App\Support\Kitchen\KitchenContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 進み具合の操作（設計書 K-11）: 承知しました・作り終えました・届けました。書くのは DayProgress。
 * undo=1 なら取り消す。終わったら、先の日は「明日」、それ以外（前の日の古い画面も）は「今日」の画面へ戻す（PRG）。
 * 店の id は受けない。無い日・この店が届けない現場は 404。
 */
final class ProgressController extends Controller
{
    public function accept(Request $request, string $date, KitchenContext $context, DayProgress $progress): RedirectResponse
    {
        $undo = $request->boolean('undo');

        return self::respond($date, $undo ? null : route('kitchen.day.accept', ['date' => $date, 'undo' => 1]), function () use ($context, $progress, $date, $undo): string {
            $progress->accept($context->account(), $date, $undo);

            // 画面を開いた後に支払いが届いて、見ていた数と違うことがあるので、承知した数を出す
            return $undo ? '「承知しました」を取り消しました' : array_sum(array_column(DaySites::of($date), 'total')).'食の注文を承知しました';
        });
    }

    public function cook(Request $request, string $date, KitchenContext $context, DayProgress $progress): RedirectResponse
    {
        $undo = $request->boolean('undo');

        return self::respond($date, $undo ? null : route('kitchen.day.cook', ['date' => $date, 'undo' => 1]), function () use ($context, $progress, $date, $undo): string {
            $progress->cook($context->account(), $date, $undo);

            return $undo ? '「作り終えました」を取り消しました' : '作り終えました';
        });
    }

    public function deliver(Request $request, string $date, int $site, KitchenContext $context, DayProgress $progress): RedirectResponse
    {
        $undo = $request->boolean('undo');

        return self::respond($date, $undo ? null : route('kitchen.day.deliver', ['date' => $date, 'site' => $site, 'undo' => 1]), function () use ($context, $progress, $date, $site, $undo): string {
            $progress->deliver($context->account(), $date, $site, $undo);

            if ($undo) {
                return '「届けました」を取り消しました';
            }

            $names = array_column(DaySites::of($date), 'name', 'siteId');
            $delivered = DayProgress::of($date, CarbonImmutable::now('UTC'))['delivered'] ?? [];

            return array_diff(array_keys($names), $delivered) === [] ? '全部の配達が終わりました' : ($names[$site] ?? '現場').'に届けました';
        });
    }

    /**
     * @param  string|null  $undo  知らせの「取り消す」の送り先。取り消した後は null
     * @param  Closure(): string  $action  操作して、知らせの字を返す
     */
    private static function respond(string $date, ?string $undo, Closure $action): RedirectResponse
    {
        try {
            [$text, $tone] = [$action(), 'ok'];
        } catch (ProgressRefused) {
            $undo = null;
            [$text, $tone] = ['画面が古くなっていました。今の様子を見て、もう一度押してください', 'alert'];
        }

        $today = JstDate::dateOf(CarbonImmutable::now('UTC'));

        return redirect()->route($date > $today ? 'kitchen.tomorrow' : 'kitchen.home')
            ->with('notice', ['for' => 'progress', 'text' => $text, 'undo' => $undo, 'tone' => $tone]);
    }
}
