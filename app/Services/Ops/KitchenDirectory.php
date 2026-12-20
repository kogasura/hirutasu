<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Models\SiteQr;
use App\Services\Audit\AuditLogger;
use App\Support\Database\UnscopedAccess;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 運営者が見る店の一覧・詳細・担当現場・オーナーの連絡先（設計書 §13-2・§6-1 O-16・admin-design K-1〜K-14）。
 * 運営者は店の文脈の外で、全部の店を引く（§11-2 の 2）。
 */
#[UnscopedAccess(reason: '運営者は全部の店を見る')]
final class KitchenDirectory
{
    /** 一覧の 1 ページの数 */
    public const int PER_PAGE = 50;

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

    /**
     * 担当現場の数（admin-design K-4）。店ごとの、QR が有効な現場の数（止めた QR は数えない・現場の止める／再開は見ない。
     * 店の詳細の担当現場の表の行の数と同じ）。店の数によらず、引くのは 1 本だけ。
     *
     * @param  iterable<Kitchen>  $kitchens
     * @return array<int, int> 店の id → 数（担当現場が無い店は入らない）
     */
    public function activeSiteCounts(iterable $kitchens): array
    {
        $ids = [];
        foreach ($kitchens as $kitchen) {
            $ids[] = $kitchen->id;
        }

        if ($ids === []) {
            return [];
        }

        /** @var array<int, int> */
        return SiteQr::query()
            ->whereIn('kitchen_id', $ids)
            ->whereNotNull('token_hash')
            ->pluck('kitchen_id')
            ->countBy()
            ->all();
    }

    /**
     * 店の担当現場（admin-design K-11）。QR が有効な行だけを、割り当てた順（site_qrs の id の順）に並べる。現場も一緒に引く。
     *
     * @return Collection<int, SiteQr>
     */
    public function activeQrsOf(Kitchen $kitchen): Collection
    {
        return SiteQr::query()
            ->where('kitchen_id', $kitchen->id)
            ->whereNotNull('token_hash')
            ->with('site')
            ->orderBy('id')
            ->get();
    }

    /**
     * 運営者の画面の店の状態の字（admin-design K-3・D-83）。止めた店（SUSPENDED）は「停止」、
     * 始めていて公開している店（isPublished）は「公開」、それ以外（準備中・確認待ち・差し戻し・公開していない）は「非公開」。
     */
    public static function stateLabel(Kitchen $kitchen): string
    {
        return match ($kitchen->status) {
            KitchenStatus::Suspended => '停止',
            KitchenStatus::Approved => self::isPublished($kitchen) ? '公開' : '非公開',
            KitchenStatus::Draft, KitchenStatus::PendingReview, KitchenStatus::Rejected => '非公開',
        };
    }

    /**
     * 画面に出す店名。名前が空なら「店名なし」。
     */
    public static function displayName(Kitchen $kitchen): string
    {
        return $kitchen->name !== '' ? $kitchen->name : '店名なし';
    }

    /**
     * 公開しているか（APPROVED で published_at がある）。
     */
    public static function isPublished(Kitchen $kitchen): bool
    {
        return $kitchen->status === KitchenStatus::Approved && $kitchen->published_at !== null;
    }

    /**
     * オーナーの氏名と電話を戻す（O-16）。1 つの tx で、先に監査を 1 行書いてから戻す。
     * 監査が書けなければ例外のまま戻さない。metadata に PII を書かない。
     * オーナーの行が無いとき・消したときは、氏名も電話も null。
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

            // 1 店に有効なログインは 1 つ。止めたログイン（disabled_at）も連絡先は持つので引く。
            // 消したログイン（deleted_at）は既定の scope で外れ、氏名も電話も null になる
            $account = KitchenAccount::query()
                ->where('kitchen_id', $kitchen->id)
                ->first();

            return [
                'name' => $account?->owner_name,
                'phone' => $account?->owner_phone,
            ];
        });
    }
}
