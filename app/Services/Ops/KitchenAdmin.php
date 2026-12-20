<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Services\Audit\AuditLogger;
use App\Support\Kitchen\MenuPhotoCount;
use App\Support\StateWrites;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 運営者が店の情報（7 項目）と写真の上限を直す（admin-design K-20〜K-24・設計書 O-23・D-85・Q-25）。
 * 弁当屋の「お店の情報」と同じ kitchens の行に書く（後から保存したほうが残る）。注文の締切・休み・メニューは書かない（K-25）。
 * 1 つの tx で店の行を握って書き、監査を 1 行書く。監査の metadata は変えた列の名前だけ（値は書かない）。
 * 何も変わらなければ、行も監査も書かない。
 * 写真の上限は、店の行を握ってから写真を数えるので、数えた後に写真が足されて上限を越えることはない
 * （写真を足す側も店の行を握って数える・P-13）。数え方は MenuPhotoCount の 1 か所。
 */
final class KitchenAdmin
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{name: string, notify_email: string, prefecture: int|null, address: string|null, phone: string|null, hours: string|null, intro: string|null}  $profile
     *
     * @throws ValidationException 写真の上限を、今の写真の数より小さくしようとしたとき・始めた店の電話を空にしようとしたとき
     */
    public function update(Kitchen $kitchen, array $profile, int $imageQuota, Operator $by): void
    {
        DB::transaction(function () use ($kitchen, $profile, $imageQuota, $by): void {
            $locked = Kitchen::query()->lockForUpdate()->findOrFail($kitchen->id);

            // 電話の必須は、握った行の状態で見直す（確かめた後に弁当屋が「お店を始める」を通したときに、始めた店の電話を空にしない）
            if ($locked->status !== KitchenStatus::Draft && $profile['phone'] === null) {
                throw ValidationException::withMessages(['phone' => '電話を入れてください']);
            }

            if ($locked->image_quota !== $imageQuota) {
                $used = MenuPhotoCount::of($locked->id);

                if ($imageQuota < $used) {
                    throw ValidationException::withMessages([
                        'image_quota' => '写真の上限は、今の写真の数（'.$used.' 枚）より少なくできません',
                    ]);
                }
            }

            // 監査の並びは書いた順（7 項目は弁当屋の側と同じ順・写真の上限は最後）。写真の上限は状態の列なので、StateWrites::run の中で書く
            $locked->forceFill([...$profile, 'image_quota' => $imageQuota]);
            $changed = array_keys($locked->getDirty());

            if ($changed === []) {
                return;
            }

            StateWrites::run(fn (): bool => $locked->save());

            $this->audit->write(
                ActorType::Operator,
                $by->id,
                'kitchen.shop_updated',
                'kitchen',
                $locked->id,
                ['detail' => ['changed' => $changed]],
            );
        });
    }

    /**
     * 店の今の写真の数（画面に出す用・上限を下げられない下限）。消していない品目の写真だけ。
     */
    public static function imageCount(Kitchen $kitchen): int
    {
        return MenuPhotoCount::of($kitchen->id);
    }
}
