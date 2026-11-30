<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * お店の情報と営業する曜日を書く（設計書 §6-2 K-3・K-9・§13-2）。
 * 値の形は FormRequest（ShopRequest）で確かめてから渡す。状態の列は書かない。
 */
final class ShopProfile
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 1 つの tx で店の行を書き、監査に 1 行書く。metadata は変えた欄の名前だけ（値は書かない）。
     * 何も変わらなければ、行も監査も書かずに false を返す。
     *
     * @param  array{name: string, notify_email: string, prefecture: int|null, address: string|null, phone: string|null, hours: string|null, closed_days_text: string|null, intro: string|null, business_weekdays: int}  $profile
     */
    public function save(Kitchen $kitchen, KitchenAccount $actor, array $profile): bool
    {
        return DB::transaction(function () use ($kitchen, $actor, $profile): bool {
            // 店は文脈の店を引き直す。入力の店の id は使わない
            $locked = Kitchen::query()->lockForUpdate()->findOrFail($kitchen->id);

            $locked->forceFill([
                'name' => $profile['name'],
                'notify_email' => $profile['notify_email'],
                'prefecture' => $profile['prefecture'],
                'address' => $profile['address'],
                'phone' => $profile['phone'],
                'hours' => $profile['hours'],
                'closed_days_text' => $profile['closed_days_text'],
                'intro' => $profile['intro'],
                'business_weekdays' => $profile['business_weekdays'],
            ]);
            $changed = array_keys($locked->getDirty());

            if ($changed === []) {
                return false;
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

            return true;
        });
    }
}
