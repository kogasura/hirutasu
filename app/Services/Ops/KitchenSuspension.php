<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\InvalidKitchenTransition;
use App\Domain\Kitchen\KitchenAction;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Kitchen\KitchenTransitions;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Services\Audit\AuditLogger;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 運営者が店を止める・再開する（設計書 §6-1 O-6・§5-3・Q-20）。APPROVED ⇄ SUSPENDED。
 * 1 つの tx で店の行をロックし、遷移の表（KitchenTransitions）で行き先を決め、状態と suspended_at を書き、監査を 1 行書く。
 * 止めても published_at と approved_via は触らない（§5-3）。オーナーのログインは止めない（O-7 は別の操作）。
 * 止めた店を QR のメニューと新しい注文から外すのは、公開の入口の側で status を見る（Q-20）。
 */
final class KitchenSuspension
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 店を止める。もう止めてあれば何もしない（押し直しで監査を重ねない）。
     *
     * @return bool 止めたら true・もう止めてあれば false
     *
     * @throws InvalidKitchenTransition 止められない状態（始める前など）のとき
     */
    public function suspend(Kitchen $kitchen, Operator $by): bool
    {
        return $this->apply($kitchen, $by, KitchenAction::Suspend);
    }

    /**
     * 止めた店を再開する。止めていなければ何もしない（押し直しで監査を重ねない）。
     *
     * @return bool 再開したら true・もう再開してあれば false
     *
     * @throws InvalidKitchenTransition 再開できない状態（始める前など）のとき
     */
    public function resume(Kitchen $kitchen, Operator $by): bool
    {
        return $this->apply($kitchen, $by, KitchenAction::Resume);
    }

    private function apply(Kitchen $kitchen, Operator $by, KitchenAction $action): bool
    {
        return DB::transaction(function () use ($kitchen, $by, $action): bool {
            $target = Kitchen::query()->lockForUpdate()->findOrFail($kitchen->id);

            // 押し直し: 行き先の状態にもうなっていれば何もしない（止めた店を止める・始めている店を再開する）
            $already = $action === KitchenAction::Suspend ? KitchenStatus::Suspended : KitchenStatus::Approved;

            if ($target->status === $already) {
                return false;
            }

            $next = KitchenTransitions::next($target->status, $action);

            StateWrites::run(function () use ($target, $next): void {
                $target->forceFill([
                    'status' => $next,
                    'suspended_at' => $next === KitchenStatus::Suspended ? CarbonImmutable::now('UTC') : null,
                ]);
                $target->save();
            });

            $this->audit->write(
                ActorType::Operator,
                $by->id,
                $action === KitchenAction::Suspend ? 'kitchen.suspended' : 'kitchen.resumed',
                'kitchen',
                $target->id,
            );

            return true;
        });
    }
}
