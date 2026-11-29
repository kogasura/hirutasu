<?php

declare(strict_types=1);

namespace App\Models\RuleData;

use App\Models\Contracts\HasStateColumns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 状態の列を持つモデル（試験の見本・走らせない）。
 */
final class StatefulKitchen extends Model implements HasStateColumns
{
    public function stateColumns(): array
    {
        return ['status'];
    }
}

/**
 * 状態の列を持たないモデル。
 */
final class PlainSite extends Model
{
    /**
     * @return HasMany<StatefulKitchen, $this>
     */
    public function kitchens(): HasMany
    {
        return $this->hasMany(StatefulKitchen::class);
    }

    /**
     * @return HasMany<PlainSite, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class);
    }
}
