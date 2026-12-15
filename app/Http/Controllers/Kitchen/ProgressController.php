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

        return self::respond($date, function () use ($context, $progress, $date, $undo): string {
            $progress->accept($context->account(), $date, $undo);

            // 画面を開いた後に支払いが届いて、見ていた数と違うことがあるので、承知した数を出す
            return $undo ? '「承知しました」を取り消しました' : array_sum(array_column(DaySites::of($date), 'total')).'食の注文を承知しました';
        });
    }

    public function cook(Request $request, string $date, KitchenContext $context, DayProgress $progress): RedirectResponse
    {
        $undo = $request->boolean('undo');

        return self::respond($date, function () use ($context, $progress, $date, $undo): string {
            $progress->cook($context->account(), $date, $undo);

            return $undo ? '「作り終えました」を取り消しました' : '作り終えました';
        });
    }

    public function deliver(Request $request, string $date, int $site, KitchenContext $context, DayProgress $progress): RedirectResponse
    {
        $undo = $request->boolean('undo');

        return self::respond($date, function () use ($context, $progress, $date, $site, $undo): string {
            $progress->deliver($context->account(), $date, $site, $undo);

            return $undo ? '「届けました」を取り消しました' : '届けました';
        });
    }

    /**
     * @param  Closure(): string  $action  操作して、知らせの字を返す
     */
    private static function respond(string $date, Closure $action): RedirectResponse
    {
        try {
            [$text, $tone] = [$action(), 'ok'];
        } catch (ProgressRefused) {
            [$text, $tone] = ['画面が古くなっていました。今の様子を見て、もう一度押してください', 'alert'];
        }

        $today = JstDate::dateOf(CarbonImmutable::now('UTC'));

        return redirect()->route($date > $today ? 'kitchen.tomorrow' : 'kitchen.home')
            ->with('notice', ['for' => 'progress', 'text' => $text, 'undo' => null, 'tone' => $tone]);
    }
}
