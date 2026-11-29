<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use App\Support\Kitchen\KitchenContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * 店の持ち物を、文脈の店の行だけに絞る（設計書 §11-2 の 1）。
 * 文脈が無いまま問い合わせると KitchenContextMissing（何も見せない側に倒す）。
 * 効くのは Eloquent だけ。クエリビルダーは素通りする。
 *
 * @implements Scope<Model>
 */
final class KitchenScope implements Scope
{
    /**
     * @param  Builder<covariant Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('kitchen_id'), app(KitchenContext::class)->id());
    }
}
