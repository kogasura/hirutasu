<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Models\Kitchen;
use App\Models\MenuItemImage;
use App\Models\Operator;
use App\Models\Scopes\KitchenScope;
use App\Services\Audit\AuditLogger;
use App\Support\Database\UnscopedAccess;
use App\Support\StateWrites;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 運営者が店の取り決め・営業許可・保険を記録し、写真の枠を変える（設計書 §6-1 O-21・D-39・Q-25）。
 * どれも 1 つの tx で店の行を握って書き、監査を 1 行書く。何も変わらなければ、行も監査も書かない。
 * 写真の数は店の文脈の外で、その店の分だけを数える。
 */
#[UnscopedAccess(reason: '運営者は店の文脈の外で、その店の写真の数を数える')]
final class KitchenCompliance
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 5 列を書く。監査の metadata は変えた欄の名前だけ（値は書かない）。
     *
     * @param  array{agreement_version: string|null, agreement_signed_at: string|null, permit_no: string|null, permit_expires_on: string|null, insurance_confirmed_at: string|null}  $data
     * @return bool 書いたら true・何も変わらなければ false
     */
    public function save(Kitchen $kitchen, array $data, Operator $by): bool
    {
        return DB::transaction(function () use ($kitchen, $data, $by): bool {
            $locked = Kitchen::query()->lockForUpdate()->findOrFail($kitchen->id);

            $locked->forceFill([
                'agreement_version' => $data['agreement_version'],
                'agreement_signed_at' => $data['agreement_signed_at'],
                'permit_no' => $data['permit_no'],
                'permit_expires_on' => $data['permit_expires_on'],
                'insurance_confirmed_at' => $data['insurance_confirmed_at'],
            ]);
            // 並びは画面の欄の順（列の順に左右されない）
            $changed = array_values(array_intersect(array_keys($data), array_keys($locked->getDirty())));

            if ($changed === []) {
                return false;
            }

            $locked->save();

            $this->audit->write(
                ActorType::Operator,
                $by->id,
                'kitchen.compliance_updated',
                'kitchen',
                $locked->id,
                ['detail' => ['changed' => $changed]],
            );

            return true;
        });
    }

    /**
     * 写真の枠を変える。店の行を握ってから写真を数えるので、数えた後に写真が足されて枠を越えることはない
     * （写真を足す側も店の行を握って数える・P-13）。監査の metadata は前と後の数。
     *
     * @return bool 変えたら true・もうその数なら false
     *
     * @throws ValidationException 今の写真の数より小さくしようとしたとき
     */
    public function setImageQuota(Kitchen $kitchen, int $quota, Operator $by): bool
    {
        return DB::transaction(function () use ($kitchen, $quota, $by): bool {
            $locked = Kitchen::query()->lockForUpdate()->findOrFail($kitchen->id);
            $before = $locked->image_quota;

            if ($before === $quota) {
                return false;
            }

            $used = self::imageCountOf($locked);

            if ($quota < $used) {
                throw ValidationException::withMessages([
                    'image_quota' => '写真の枠は、今の写真の数（'.$used.' 枚）より少なくできません',
                ]);
            }

            StateWrites::run(function () use ($locked, $quota): void {
                $locked->forceFill(['image_quota' => $quota]);
                $locked->save();
            });

            $this->audit->write(
                ActorType::Operator,
                $by->id,
                'kitchen.image_quota_changed',
                'kitchen',
                $locked->id,
                ['detail' => ['from' => $before, 'to' => $quota]],
            );

            return true;
        });
    }

    /**
     * 店の今の写真の数（画面に出す用）。
     */
    public function imageCount(Kitchen $kitchen): int
    {
        return self::imageCountOf($kitchen);
    }

    private static function imageCountOf(Kitchen $kitchen): int
    {
        return MenuItemImage::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $kitchen->id)
            ->count();
    }
}
