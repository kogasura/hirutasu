<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Models\Site;
use App\Models\SiteQr;
use App\Services\Audit\AuditLogger;
use App\Support\Database\UnscopedAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 運営者が見る店の一覧・詳細・担当現場・オーナーの連絡先（設計書 §13-2・§6-1 O-16・admin-design K-1〜K-14）。
 * 運営者は店の文脈の外で、全部の店を引く（§11-2 の 2）。
 */
#[UnscopedAccess(reason: '運営者は全部の店を見る')]
final class KitchenDirectory
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 店の一覧。新しい順（同じ時刻は id の大きい順）に 20 件ずつ（ListSearch::paginate）。消した店は出さない。
     * 絞り込みの条件（?name=&address=&status=&site=）を全部満たす店だけを出す。
     * 店名と住所（都道府県名＋住所）は部分一致。状態は stateLabel と同じ決め方（公開・非公開・停止）。
     * 担当現場の「なし」は有効な QR が無い店、現場の id はその現場に有効な QR がある店（一覧の現場の列と同じ意味）。
     *
     * @param  array{name: string, address: string, status: string, site: string}  $filters
     * @return LengthAwarePaginator<int, Kitchen>
     */
    public function paginate(array $filters, mixed $page): LengthAwarePaginator
    {
        $query = Kitchen::query();
        ListSearch::whereContains($query, 'name', $filters['name']);
        ListSearch::whereAddressContains($query, $filters['address']);

        match ($filters['status']) {
            'public' => $query->where('status', KitchenStatus::Approved)->whereNotNull('published_at'),
            'private' => $query->where('status', '!=', KitchenStatus::Suspended)
                ->where(fn ($q) => $q->where('status', '!=', KitchenStatus::Approved)->orWhereNull('published_at')),
            'suspended' => $query->where('status', KitchenStatus::Suspended),
            default => null,
        };

        $assigned = SiteQr::query()->whereNotNull('token_hash')->select('kitchen_id');
        match ($filters['site']) {
            '' => null,
            'none' => $query->whereNotIn('id', $assigned),
            default => $query->whereIn('id', $assigned->where('site_id', (int) $filters['site'])),
        };

        return ListSearch::paginate($query->orderByDesc('created_at')->orderByDesc('id'), $page, $filters);
    }

    /**
     * 店の一覧の「担当現場」の絞り込みの選択肢。一覧に出る店（消していない店）の有効な QR がある現場を、
     * 名前の順（同じ名前は id の順）に並べる。
     *
     * @return array<int, string> 現場の id → 現場名
     */
    public function assignedSiteOptions(): array
    {
        /** @var array<int, string> */
        return Site::query()
            ->whereIn('id', SiteQr::query()->whereNotNull('token_hash')->whereHas('kitchen')->select('site_id'))
            ->orderBy('name')
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();
    }

    /** 消していない店が 1 つでもあるか（条件に合う店が無いとき、店が 1 つも無いのかを分ける） */
    public function hasAny(): bool
    {
        return Kitchen::query()->exists();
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
