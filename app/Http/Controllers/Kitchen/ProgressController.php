<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Time\JstDate;
use App\Http\Controllers\Controller;
use App\Services\Kitchen\DayProgress;
use App\Services\Kitchen\ProgressRefused;
use App\Support\Kitchen\KitchenContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 進み具合の操作（設計書 K-11）: 承知しました・作り終えました・届けました。書くのは DayProgress。
 * undo=1 なら取り消す。終わったら、今日の日は「今日」、先の日は「明日」の画面へ戻す（PRG）。
 * 店の id は受けない。無い日・この店が届けない現場は 404。
 */
final class ProgressController extends Controller
{
    public function accept(Request $request, string $date, KitchenContext $context, DayProgress $progress): RedirectResponse
    {
        $undo = $request->boolean('undo');

        return self::respond($date, $undo ? '「承知しました」を取り消しました' : '注文を承知しました', fn () => $progress->accept($context->account(), $date, $undo));
    }

    public function cook(Request $request, string $date, KitchenContext $context, DayProgress $progress): RedirectResponse
    {
        $undo = $request->boolean('undo');

        return self::respond($date, $undo ? '「作り終えました」を取り消しました' : '作り終えました', fn () => $progress->cook($context->account(), $date, $undo));
    }

    public function deliver(Request $request, string $date, int $site, KitchenContext $context, DayProgress $progress): RedirectResponse
    {
        $undo = $request->boolean('undo');

        return self::respond($date, $undo ? '「届けました」を取り消しました' : '届けました', fn () => $progress->deliver($context->account(), $date, $site, $undo));
    }

    /**
     * @param  Closure(): void  $action
     */
    private static function respond(string $date, string $text, Closure $action): RedirectResponse
    {
        $tone = 'ok';

        try {
            $action();
        } catch (ProgressRefused) {
            [$text, $tone] = ['画面が古くなっていました。今の様子を見て、もう一度押してください', 'alert'];
        }

        $today = JstDate::dateOf(CarbonImmutable::now('UTC'));

        return redirect()->route($date === $today ? 'kitchen.home' : 'kitchen.tomorrow')
            ->with('notice', ['for' => 'progress', 'text' => $text, 'undo' => null, 'tone' => $tone]);
    }
}
