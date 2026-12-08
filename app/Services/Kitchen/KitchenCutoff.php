<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Domain\ServiceDay\CreatedServiceDay;
use App\Domain\ServiceDay\CutoffPolicy;
use App\Domain\ServiceDay\CutoffRule;
use App\Domain\ServiceDay\ServiceCalendar;
use App\Domain\ServiceDay\ServiceDayStatus;
use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Order;
use App\Models\ServiceDay;
use App\Services\Audit\AuditLogger;
use App\Services\Order\AcceptingDays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 店の締切の決まり（kitchens.cutoff_days_before・cutoff_minute）を書く（D-67・計画 docs/plan/shop-cutoff.md の C-4・C-7）。
 * 変えた締切は、まだ注文の無い日から効く。今日（JST）以降の OPEN のお弁当の日の行のうち、PAID か PENDING の注文が無い行の締切を
 * 新しい決まりで焼き直す。注文がある行は前の締切のまま（作業員に前の取消の期限を見せて受けたため）。
 * 店の文脈の中で呼ぶ。お弁当の日と注文は文脈の店の物だけを引く（BelongsToKitchen の scope）。店の id は入力で受けない。
 */
final class KitchenCutoff
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 次のお弁当の日（今日〔JST〕より後の最初のお弁当の日・'Y-m-d'・C-8）と、その日の作り済みの行（無ければ null）。無ければ null。
     * 締切を過ぎた日も入る（ServiceCalendar::nextServiceDate）。行がある日は行の締切が正（C-3）。
     *
     * @return array{date: string, row: CreatedServiceDay|null}|null
     */
    public static function nextServiceDay(Kitchen $kitchen, CarbonImmutable $now): ?array
    {
        $days = AcceptingDays::of($kitchen, $now);
        $date = ServiceCalendar::nextServiceDate(JstDate::dateOf($now), $kitchen->business_weekdays, $days['exceptions'], array_values($days['created']));

        return $date === null ? null : ['date' => $date, 'row' => $days['created'][$date] ?? null];
    }

    /**
     * 保存しても締切を焼き直さない行か（OPEN でない行と、PAID か PENDING の注文がある行・save と同じ決まり）。
     */
    public static function keepsCutoff(CreatedServiceDay $day): bool
    {
        return $day->status !== ServiceDayStatus::Open->value || $day->hasPaidOrPendingOrders;
    }

    /**
     * 締切の決まりを書き、注文の無い行の締切を焼き直す（1 つの tx）。変わらなければ何も書かない（監査も書かない）。
     *
     * ロックの順は、店の行（FOR UPDATE）→ お弁当の日の行（FOR UPDATE・日付の順）。
     * - 注文の tx1（OrderPlacement）はお弁当の日の行を握った後に店の行をロックしない（店はロックを取らずに読む）ので、向きがぶつからない。
     * - 注文の前にお弁当の日の行を作る所（OrderPlacement::prepareServiceDay）は、店の行を FOR SHARE で読んでから行を作る。
     *   保存が先なら確定を待って新しい決まりで作り、作るのが先ならこの tx が待った後にその行も焼き直す（前の決まりの行を残さない）。
     * - 注文があるかは、行を握った後に数える（握る前の数えは、その後に tx1 が作る PENDING を見落とす）。
     * - 休みにする口（ClosureCalendar::setDay・addHolidays）とは向きが逆になりうる（あちらは日の行を、始めにある行と書いた後に増えた行の 2 回に分けて握るので、日付の順が崩れる）ので 1213 が出うる。
     *   外への副作用が無いので、1213 で戻ったら tx を 1 回だけやり直す（DB::transaction の 2 回目。Laravel は 1205 もやり直しに数える）。
     */
    public function save(Kitchen $kitchen, KitchenAccount $actor, CutoffRule $rule): void
    {
        $today = JstDate::dateOf(CarbonImmutable::now('UTC'));

        DB::transaction(function () use ($kitchen, $actor, $rule, $today): void {
            // 店は文脈の店を引き直す。入力の店の id は使わない
            $locked = Kitchen::query()->lockForUpdate()->findOrFail($kitchen->id);
            $before = $locked->cutoffRule();

            if ($before->daysBefore === $rule->daysBefore && $before->minute === $rule->minute) {
                return;
            }

            $locked->forceFill(['cutoff_days_before' => $rule->daysBefore, 'cutoff_minute' => $rule->minute])->save();

            $days = ServiceDay::query()
                ->where('service_date', '>=', $today)
                ->where('status', ServiceDayStatus::Open->value)
                ->orderBy('service_date')
                ->lockForUpdate()
                ->get();
            $withOrders = array_flip(AcceptingDays::serviceDayIdsWithLiveOrders(
                Order::query(),
                array_values($days->map(static fn (ServiceDay $day): int => $day->id)->all()),
            ));
            $updated = 0;

            foreach ($days as $day) {
                if (isset($withOrders[$day->id])) {
                    continue;
                }

                $day->forceFill(['cutoff_at' => CutoffPolicy::cutoffAt(JstDate::dateOf($day->service_date), $rule)]);

                if ($day->isDirty('cutoff_at')) {
                    $day->save();
                    $updated++;
                }
            }

            $this->audit->write(
                ActorType::KitchenOwner,
                $actor->id,
                'kitchen.cutoff_changed',
                'kitchen',
                $locked->id,
                ['detail' => [
                    'before' => ['daysBefore' => $before->daysBefore, 'minute' => $before->minute],
                    'after' => ['daysBefore' => $rule->daysBefore, 'minute' => $rule->minute],
                    'updatedDays' => $updated,
                ]],
            );
        }, 2);
    }
}
