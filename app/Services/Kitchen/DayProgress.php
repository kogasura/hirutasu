<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Domain\Order\OrderStatus;
use App\Domain\ServiceDay\ServiceDayStatus;
use App\Domain\Time\JstDate;
use App\Models\KitchenAccount;
use App\Models\KitchenDelivery;
use App\Models\Order;
use App\Models\ServiceDay;
use App\Services\Audit\AuditLogger;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * お弁当の日の進み具合（設計書 K-11）: 承知しました → 作り終えました → 届けました（現場ごと）。店の文脈の中で呼ぶ。
 * - 承知しました: 締切の後で、支払い済みの注文がある日。今日から先の日に押せる。
 *   同じ tx でお弁当の日を OPEN → CLOSED に進める。承知した後に届いた支払いは PaymentRecorder が自動で返金し、数が増えない（§5-3）。
 * - 作り終えました: 承知した後。今日の日だけ。
 * - 届けました: 作り終えた後。今日の日だけ。支払い済みの注文がある現場だけ。
 * 取り消せるのは次の段へ進む前だけ（届けたは現場ごとにいつでも）。承知を取り消しても、お弁当の日は CLOSED のまま（逆へ戻さない・§5-3）。
 * もうその形なら何もしない（押し直し。監査も書かない）。順に合わなければ ProgressRefused。
 * ロックは、どの操作もお弁当の日の行（FOR UPDATE）を最初に握る（§12-1）。時刻は握った後に決める。
 */
final class DayProgress
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 画面に出す進み具合。お弁当の日の行か支払い済みの注文が無い日と、締切の前は null。
     *
     * @return array{accepted: bool, cooked: bool, delivered: list<int>}|null delivered は届けた現場の id
     */
    public static function of(string $date, CarbonImmutable $now): ?array
    {
        $day = ServiceDay::query()->where('service_date', $date)->first();

        if ($day === null || $now < $day->cutoff_at || ! self::paidOrdersExist($day)) {
            return null;
        }

        return [
            'accepted' => $day->accepted_at !== null,
            'cooked' => $day->cooked_at !== null,
            'delivered' => array_values(KitchenDelivery::query()->where('service_day_id', $day->id)->get()
                ->map(static fn (KitchenDelivery $delivery): int => $delivery->site_id)->all()),
        ];
    }

    public function accept(KitchenAccount $actor, string $date, bool $undo): void
    {
        $this->onDay($date, false, function (ServiceDay $day, CarbonImmutable $now) use ($actor, $undo): void {
            if (($day->accepted_at !== null) !== $undo) {
                return;
            }

            if ($undo ? $day->cooked_at !== null : ($now < $day->cutoff_at || ! self::paidOrdersExist($day))) {
                throw new ProgressRefused('今は承知・取り消しができません。');
            }

            $columns = ['accepted_at' => $undo ? null : $now];

            if (! $undo && $day->status->canAdvanceTo(ServiceDayStatus::Closed)) {
                $columns['status'] = ServiceDayStatus::Closed;
            }

            $this->write($actor, $day, $columns, $undo ? 'service_day.accept_undone' : 'service_day.accepted');
        });
    }

    public function cook(KitchenAccount $actor, string $date, bool $undo): void
    {
        $this->onDay($date, true, function (ServiceDay $day, CarbonImmutable $now) use ($actor, $undo): void {
            if (($day->cooked_at !== null) !== $undo) {
                return;
            }

            if ($undo ? KitchenDelivery::query()->where('service_day_id', $day->id)->exists() : $day->accepted_at === null) {
                throw new ProgressRefused('今は作り終えた・取り消しができません。');
            }

            $this->write($actor, $day, ['cooked_at' => $undo ? null : $now], $undo ? 'service_day.cook_undone' : 'service_day.cooked');
        });
    }

    /**
     * @throws ModelNotFoundException その日にこの店が届けない現場のとき
     */
    public function deliver(KitchenAccount $actor, string $date, int $siteId, bool $undo): void
    {
        $this->onDay($date, true, function (ServiceDay $day, CarbonImmutable $now) use ($actor, $siteId, $undo): void {
            if (! self::paidOrdersExist($day, $siteId)) {
                throw new ModelNotFoundException;
            }

            $delivery = KitchenDelivery::query()->where('service_day_id', $day->id)->where('site_id', $siteId)->first();

            if (($delivery !== null) !== $undo) {
                return;
            }

            if ($delivery !== null) {
                $delivery->delete();
            } else {
                if ($day->cooked_at === null) {
                    throw new ProgressRefused('作り終えるまで、届けたにできません。');
                }

                (new KitchenDelivery)->forceFill([
                    'service_day_id' => $day->id,
                    'kitchen_id' => $day->kitchen_id,
                    'site_id' => $siteId,
                    'delivered_at' => $now,
                    'delivered_by' => $actor->id,
                ])->save();
            }

            $this->audit->write(ActorType::KitchenOwner, $actor->id, $undo ? 'service_day.delivery_undone' : 'service_day.delivered', 'service_day', $day->id, [
                'detail' => ['siteId' => $siteId],
            ]);
        });
    }

    /**
     * その日（JST の 'Y-m-d'）の行を握って操作する。行が無い日・今日より前の日・（$todayOnly なら）今日でない日は見つからない扱い。
     *
     * @param  Closure(ServiceDay, CarbonImmutable): void  $action
     *
     * @throws ModelNotFoundException
     */
    private function onDay(string $date, bool $todayOnly, Closure $action): void
    {
        DB::transaction(function () use ($date, $todayOnly, $action): void {
            $day = ServiceDay::query()->where('service_date', $date)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now('UTC');
            $today = JstDate::dateOf($now);

            if ($date < $today || ($todayOnly && $date !== $today)) {
                throw new ModelNotFoundException;
            }

            $action($day, $now);
        });
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function write(KitchenAccount $actor, ServiceDay $day, array $columns, string $action): void
    {
        StateWrites::run(fn (): bool => $day->forceFill($columns)->save());
        $this->audit->write(ActorType::KitchenOwner, $actor->id, $action, 'service_day', $day->id);
    }

    private static function paidOrdersExist(ServiceDay $day, ?int $siteId = null): bool
    {
        $orders = Order::query()->where('service_day_id', $day->id)->where('status', OrderStatus::Paid->value);

        return ($siteId === null ? $orders : $orders->where('site_id', $siteId))->exists();
    }
}
