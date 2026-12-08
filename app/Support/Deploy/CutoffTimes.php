<?php

declare(strict_types=1);

namespace App\Support\Deploy;

use App\Domain\ServiceDay\ServiceDayStatus;
use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\Scopes\KitchenScope;
use App\Models\ServiceDay;
use App\Support\Database\UnscopedAccess;
use Carbon\CarbonImmutable;

/**
 * デプロイの出さない窓を作る、店の締切の時刻（JST の 'H:i'）を集める（D-67・計画 docs/plan/shop-cutoff.md の C-9）。
 * 元は 2 つ。店の決まりの時刻（行の無い日は、注文の最初の 1 件がこの決まりで行を作る）と、近くの OPEN の行の締切（行の値が正・§6-5）。
 * 店の決まりは、削除していない全部の店から取る。掲載をやめた店（停止など）も、受付中の日の行を持ちうるうえ、
 * 状態で絞ると見落としが出たときに締切の近くに出してしまう。時刻の数は多くても 29（6:00〜20:00 の 30 分ごと）なので、広く取る。
 * 読むだけ。出すのは時刻だけで、店の名前や PII を読まない（列を絞って引く）。
 */
#[UnscopedAccess(reason: 'デプロイの窓は全部の店の締切から作るので、店の文脈を張らずに全部の店のお弁当の日を読む。読むだけで、出すのは時刻だけ（D-67・C-9）')]
final class CutoffTimes
{
    /** 行の締切を見る先の長さ（時間） */
    public const int AHEAD_HOURS = 48;

    /** 行の締切を見る後ろの長さ（分）。締切の後ろ 30 分も窓なので、過ぎたばかりの締切も入れる */
    public const int BEHIND_MINUTES = 30;

    /**
     * 締切の時刻（JST の 'H:i'）を、重ねずに早い順で返す。
     *
     * @param  CarbonImmutable  $now  今の時刻（UTC）。行の締切の範囲を決める（SQL の NOW() を使わない）
     * @return list<string>
     */
    public static function at(CarbonImmutable $now): array
    {
        $times = [];

        foreach (Kitchen::query()->select('cutoff_minute')->distinct()->get() as $kitchen) {
            $times[] = sprintf('%02d:%02d', intdiv($kitchen->cutoff_minute, 60), $kitchen->cutoff_minute % 60);
        }

        foreach (ServiceDay::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('status', ServiceDayStatus::Open->value)
            ->where('cutoff_at', '>=', $now->subMinutes(self::BEHIND_MINUTES))
            ->where('cutoff_at', '<=', $now->addHours(self::AHEAD_HOURS))
            ->select('cutoff_at')
            ->distinct()
            ->get() as $day) {
            $times[] = JstDate::timeOf($day->cutoff_at);
        }

        $times = array_values(array_unique($times));
        sort($times);

        return $times;
    }
}
