<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * お店の情報と、毎週の休み（営業する曜日）を書く（設計書 §6-2 K-3・K-9・§13-2・D-63）。
 * 値の形は FormRequest（ShopRequest・WeekdaysRequest）で確かめてから渡す。状態の列は書かない。
 * お店の情報の保存は営業する曜日と定休日の字（closed_days_text）を書かない（D-63 でフォームから外した）。
 * 営業する曜日を外しても、その曜日のお弁当の日と注文と日ごとの例外は触らない（PAID か PENDING の注文がある日は受付を続ける・D-45）。
 */
final class ShopProfile
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * お店の情報を書く。
     *
     * @param  array{name: string, notify_email: string, prefecture: int|null, address: string|null, phone: string|null, hours: string|null, intro: string|null}  $profile
     */
    public function save(Kitchen $kitchen, KitchenAccount $actor, array $profile): void
    {
        $this->write($kitchen, $actor, $profile);
    }

    /**
     * 営業する曜日（kitchens.business_weekdays のビット）を書く。
     */
    public function saveWeekdays(Kitchen $kitchen, KitchenAccount $actor, int $businessWeekdays): void
    {
        $this->write($kitchen, $actor, ['business_weekdays' => $businessWeekdays]);
    }

    /**
     * 1 つの tx で店の行を書き、監査に 1 行書く。metadata は変えた欄の名前だけ（値は書かない）。
     * 何も変わらなければ、行も監査も書かない。
     *
     * @param  array<string, int|string|null>  $values  列 => 値
     */
    private function write(Kitchen $kitchen, KitchenAccount $actor, array $values): void
    {
        DB::transaction(function () use ($kitchen, $actor, $values): void {
            // 店は文脈の店を引き直す。入力の店の id は使わない
            $locked = Kitchen::query()->lockForUpdate()->findOrFail($kitchen->id);

            $locked->forceFill($values);
            $changed = array_keys($locked->getDirty());

            if ($changed === []) {
                return;
            }

            $locked->save();

            $this->audit->write(
                ActorType::KitchenOwner,
                $actor->id,
                'kitchen.shop_updated',
                'kitchen',
                $locked->id,
                ['detail' => ['changed' => $changed]],
            );
        });
    }
}
