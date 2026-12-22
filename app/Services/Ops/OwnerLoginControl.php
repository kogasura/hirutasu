<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\TrustedDevices;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 運営者が店のオーナーのログインを止める・戻す（設計書 §6-1 O-7）。店を止めること（O-6）とは別の操作。
 * 止めると、オーナーは次の要求でログインしていない扱いになる（ActiveEloquentUserProvider が止めた行を返さない）。
 * 止めるときにログインの版（login_version）を上げ、「ログインしたまま」の cookie も作り直す。
 * 戻した後も、止める前のセッションと cookie では入れない（App\Auth\KitchenLoginVersion）。
 * 止めると、信じた端末も消す（D-102）。戻した後は、どの端末でも次のログインで確認コードを聞く。
 * 監査の metadata にメールと氏名を書かない。
 */
final class OwnerLoginControl
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TrustedDevices $devices,
    ) {}

    /**
     * 店のオーナーのログイン（消したログインは引かない）。無ければ null。画面の出し分けに使う。
     */
    public static function ownerOf(Kitchen $kitchen): ?KitchenAccount
    {
        return KitchenAccount::query()->where('kitchen_id', $kitchen->id)->first();
    }

    /**
     * オーナーのログインを止める。もう止めてあれば何もしない（押し直しで監査を重ねない）。
     * オーナーのログインが無ければ 404。
     *
     * @return bool 止めたら true・もう止めてあれば false
     */
    public function disable(Kitchen $kitchen, Operator $by): bool
    {
        return DB::transaction(function () use ($kitchen, $by): bool {
            $target = self::lockOwner($kitchen);

            if ($target->disabled_at !== null) {
                return false;
            }

            StateWrites::run(function () use ($target): void {
                $target->forceFill([
                    'disabled_at' => CarbonImmutable::now('UTC'),
                    'login_version' => $target->login_version + 1,
                    'remember_token' => Str::random(60),
                ]);
                $target->save();
            });

            // 行を握った後に消す（アカウントの行 → trusted_devices の順に握る）
            $this->devices->forgetAll($target);

            $this->writeAudit($by, $target, 'kitchen_account.disabled');

            return true;
        });
    }

    /**
     * 止めたオーナーのログインを戻す。止めていなければ何もしない（押し直しで監査を重ねない）。
     * オーナーのログインが無ければ 404。
     *
     * @return bool 戻したら true・もう戻してあれば false
     */
    public function enable(Kitchen $kitchen, Operator $by): bool
    {
        return DB::transaction(function () use ($kitchen, $by): bool {
            $target = self::lockOwner($kitchen);

            if ($target->disabled_at === null) {
                return false;
            }

            StateWrites::run(function () use ($target): void {
                $target->forceFill(['disabled_at' => null]);
                $target->save();
            });

            $this->writeAudit($by, $target, 'kitchen_account.enabled');

            return true;
        });
    }

    /** 店のオーナーのログインの行をロックして引く。tx の中で呼ぶ */
    private static function lockOwner(Kitchen $kitchen): KitchenAccount
    {
        return KitchenAccount::query()
            ->where('kitchen_id', $kitchen->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function writeAudit(Operator $by, KitchenAccount $target, string $action): void
    {
        $this->audit->write(
            ActorType::Operator,
            $by->id,
            $action,
            'kitchen_account',
            $target->id,
            ['detail' => ['kitchenId' => $target->kitchen_id]],
        );
    }
}
