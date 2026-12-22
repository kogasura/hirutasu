<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenSignup;
use App\Models\Operator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * 運営者が見る店のアカウント（オーナーのログイン）の一覧（店の「アカウントと招待」）。
 * 出すのはログインのメール・店・状態だけ。オーナーの氏名と電話（暗号の PII）は引かない・探さない。
 * 消したアカウントと、消した店のアカウントは出さない（店の一覧が消した店を出さないのと同じ）。
 * 止める・戻すは OwnerLoginControl（店の詳細の「オーナーのログインを止める／戻す」と同じ物）。
 */
final class KitchenAccountDirectory
{
    /** 状態の絞り込みの値（利用中・停止中） */
    public const array STATUSES = ['active', 'disabled'];

    /**
     * 新しい順（id の大きい順）に 20 件ずつ（ListSearch::paginate）。店も一緒に引く。
     * 絞り込みの条件（?email=&name=&status=）を全部満たす物だけを出す。メールと店名は部分一致。
     *
     * @param  array{email: string, name: string, status: string}  $filters
     * @return LengthAwarePaginator<int, KitchenAccount>
     */
    public function paginate(array $filters, mixed $page): LengthAwarePaginator
    {
        $query = KitchenAccount::query()
            ->with('kitchen')
            ->whereHas('kitchen', function (Builder $kitchens) use ($filters): void {
                /** @var Builder<Kitchen> $kitchens */
                ListSearch::whereContains($kitchens, 'name', $filters['name']);
            });
        ListSearch::whereContains($query, 'email', $filters['email']);

        match ($filters['status']) {
            'active' => $query->whereNull('disabled_at'),
            'disabled' => $query->whereNotNull('disabled_at'),
            default => null,
        };

        return ListSearch::paginate($query->orderByDesc('id'), $page, $filters);
    }

    /** 一覧に出るアカウント（消していない店の、消していないアカウント）が 1 つでもあるか */
    public function hasAny(): bool
    {
        return KitchenAccount::query()->whereHas('kitchen')->exists();
    }

    /**
     * まだ受け取っていない招待（新しい順）。期限の切れた物も、片付け（KitchenSignupPruner）で消えるまで出す。
     * 送り直しなどで止めた前の行は出さない（同じメールの、いちばん新しい招待だけ）。
     * 自分で登録し直してアカウントができたメールと、運営者にあるメールも出さない。
     *
     * @return Collection<int, KitchenSignup>
     */
    public function pendingInvitations(): Collection
    {
        $latest = KitchenSignup::query()->selectRaw('MAX(id)')->whereNotNull('invited_by_operator_id')->groupBy('email');

        return KitchenSignup::query()
            ->whereIn('id', $latest)
            ->whereNull('used_at')
            ->whereNotIn('email', KitchenAccount::query()->select('email'))
            ->whereNotIn('email', Operator::query()->select('email'))
            ->orderByDesc('id')
            ->get();
    }
}
