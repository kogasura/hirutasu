<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * 店とオーナーの情報を書く（設計書 §13-2・§6-2 K-4）。
 * 値の形は FormRequest で確かめてから渡す。状態の列は書かない。
 */
final class KitchenProfile
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * はじめの情報を保存する。1 つの tx で、店の名前と発注の知らせの宛先、オーナーの氏名と電話（暗号）を書く。
     * 監査に 1 行書く。metadata に PII を書かない。
     */
    public function saveSetup(
        KitchenAccount $account,
        string $name,
        string $notifyEmail,
        #[\SensitiveParameter] string $ownerName,
        #[\SensitiveParameter] string $ownerPhone,
    ): void {
        DB::transaction(function () use ($account, $name, $notifyEmail, $ownerName, $ownerPhone): void {
            // 店はログインのアカウントから引く。入力の店の id は使わない
            $kitchen = Kitchen::query()->lockForUpdate()->findOrFail($account->kitchen_id);
            $owner = KitchenAccount::query()->lockForUpdate()->findOrFail($account->id);

            $kitchen->forceFill([
                'name' => $name,
                'notify_email' => $notifyEmail,
            ]);
            $kitchen->save();

            // 氏名と電話は cast が暗号文の列に置く
            $owner->forceFill([
                'owner_name' => $ownerName,
                'owner_phone' => $ownerPhone,
            ]);
            $owner->save();

            $this->audit->write(
                ActorType::KitchenOwner,
                $owner->id,
                'kitchen.setup_saved',
                'kitchen',
                $kitchen->id,
            );
        });
    }
}
