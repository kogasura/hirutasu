<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Services\Audit\AuditLogger;
use App\Support\Database\UnscopedAccess;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

/**
 * 運営者が見る店の一覧・詳細・オーナーの連絡先（設計書 §13-2・§6-1 O-16）。
 * 運営者は店の文脈の外で、全部の店を引く（§11-2 の 2）。
 */
#[UnscopedAccess(reason: '運営者は全部の店を見る')]
final class KitchenDirectory
{
    /** 一覧の 1 ページの数 */
    public const int PER_PAGE = 50;

    /** 状態の字（vendor-screens の「店の状態」と同じ字） */
    private const array STATUS_LABELS = [
        'DRAFT' => '準備中',
        'PENDING_REVIEW' => '確認待ち',
        'APPROVED' => '公開できる',
        'REJECTED' => '差し戻し',
        'SUSPENDED' => '止めている',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 店の一覧。新しい順に 50 件ずつ。消した店は出さない。
     *
     * @return Paginator<int, Kitchen>
     */
    public function paginate(): Paginator
    {
        return Kitchen::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->simplePaginate(self::PER_PAGE);
    }

    public static function statusLabel(KitchenStatus $status): string
    {
        return self::STATUS_LABELS[$status->value];
    }

    /**
     * 状態の点の形（設計書 §13-3）。まだ＝白抜き・始めている＝緑・止めている／差し戻し＝赤い四角。
     */
    public static function statusClass(KitchenStatus $status): string
    {
        return match ($status) {
            KitchenStatus::Draft, KitchenStatus::PendingReview => 'state--open',
            KitchenStatus::Approved => 'state--done',
            KitchenStatus::Suspended, KitchenStatus::Rejected => 'state--alert',
        };
    }

    /**
     * 公開しているか（APPROVED で published_at がある）。
     */
    public static function isPublished(Kitchen $kitchen): bool
    {
        return $kitchen->status === KitchenStatus::Approved && $kitchen->published_at !== null;
    }

    /**
     * 店の取り決め・許可・保険の 5 列（O-21）が入っているか。並びは画面の順。
     *
     * @return array<string, bool>
     */
    public static function records(Kitchen $kitchen): array
    {
        return [
            '取り決めの版' => $kitchen->agreement_version !== null && $kitchen->agreement_version !== '',
            '取り決めを結んだ日' => $kitchen->agreement_signed_at !== null,
            '営業許可の番号' => $kitchen->permit_no !== null && $kitchen->permit_no !== '',
            '営業許可の期限' => $kitchen->permit_expires_on !== null,
            '保険を確かめた日' => $kitchen->insurance_confirmed_at !== null,
        ];
    }

    /**
     * オーナーの氏名と電話を戻す（O-16）。1 つの tx で、先に監査を 1 行書いてから戻す。
     * 監査が書けなければ例外のまま戻さない。metadata に PII を書かない。
     * オーナーの行が無いときは、氏名も電話も null。
     *
     * @return array{name: string|null, phone: string|null}
     */
    public function revealOwnerContact(Operator $operator, Kitchen $kitchen): array
    {
        return DB::transaction(function () use ($operator, $kitchen): array {
            $this->audit->write(
                ActorType::Operator,
                $operator->id,
                'kitchen.owner_contact_viewed',
                'kitchen',
                $kitchen->id,
            );

            // 1 店に有効なログインは 1 つ。止めたログインも連絡先は持つので引く
            $account = KitchenAccount::query()
                ->where('kitchen_id', $kitchen->id)
                ->orderBy('id')
                ->first();

            return [
                'name' => $account?->owner_name,
                'phone' => $account?->owner_phone,
            ];
        });
    }
}
