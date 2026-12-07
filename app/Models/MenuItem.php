<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Menu\TaxCategory;
use App\Models\Concerns\BelongsToKitchen;
use App\Models\Concerns\StoresDatesInUtc;
use Carbon\CarbonImmutable;
use Database\Factories\MenuItemFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 店の品目（設計書 §10-3・§6-2 K-5・K-6・Q-43・D-28）。店の持ち物で、店の文脈で絞って引く（§11-2 の 1）。
 * 単価は円の整数で税込。is_daily は日替わりの枠（一旦なくした・D-53。アプリは見ず、戻すときのために列を残す）。
 * is_resting は品目の「休み」（QR に出さない）。daily_limit は 1 日の上限の個数（NULL は上限なし・0 は売り切れ・D-65）。
 * 消すのは soft delete。書くのは Service から forceFill で行う。
 *
 * @property int $id
 * @property int $kitchen_id
 * @property string $name
 * @property int $unit_price
 * @property TaxCategory $tax_category
 * @property bool $is_daily
 * @property bool $is_resting
 * @property int $sort_order
 * @property int|null $daily_limit
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read MenuItemImage|null $image
 * @property-read Collection<int, DailyMenu> $dailyMenus
 */
class MenuItem extends Model
{
    use BelongsToKitchen;

    /** @use HasFactory<MenuItemFactory> */
    use HasFactory, SoftDeletes, StoresDatesInUtc;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 一括では埋めない */
    protected $fillable = [];

    /**
     * 列の既定（DB の既定と同じ）。作った直後のインスタンスも null にしない。
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'tax_category' => 'REDUCED',
        'is_daily' => false,
        'is_resting' => false,
        'sort_order' => 0,
    ];

    /**
     * 1 品目 1 枚の写真。
     *
     * @return HasOne<MenuItemImage, $this>
     */
    public function image(): HasOne
    {
        return $this->hasOne(MenuItemImage::class);
    }

    /**
     * 日替わりの枠の、お弁当の日ごとの品名。
     *
     * @return HasMany<DailyMenu, $this>
     */
    public function dailyMenus(): HasMany
    {
        return $this->hasMany(DailyMenu::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kitchen_id' => 'integer',
            'unit_price' => 'integer',
            'tax_category' => TaxCategory::class,
            'is_daily' => 'boolean',
            'is_resting' => 'boolean',
            'sort_order' => 'integer',
            'daily_limit' => 'integer',
            'deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
