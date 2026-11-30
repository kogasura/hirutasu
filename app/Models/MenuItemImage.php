<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToKitchen;
use App\Models\Concerns\StoresDatesInUtc;
use Carbon\CarbonImmutable;
use Database\Factories\MenuItemImageFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 品目の写真の印（設計書 §10-3・§6-2 K-7・§9-9）。中身はファイルに置く。1 品目 1 枚。
 * 店の持ち物で、店の文脈で絞って引く（§11-2 の 1）。kitchen_id は品目の店と同じ（複合 FK）。
 * public_key は認証なしの URL に使う鍵。配列と JSON には出さない。
 * disabled_at は写真を 1 枚ずつ止めた印（Q-25）。あれば配信は 404。
 * 書くのは Service から forceFill で行う。
 *
 * @property int $id
 * @property int $menu_item_id
 * @property int $kitchen_id
 * @property string $public_key
 * @property string $content_type
 * @property int $byte_size
 * @property CarbonImmutable|null $disabled_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Hidden(['public_key'])]
class MenuItemImage extends Model
{
    use BelongsToKitchen;

    /** @use HasFactory<MenuItemImageFactory> */
    use HasFactory, StoresDatesInUtc;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 一括では埋めない */
    protected $fillable = [];

    /**
     * @return BelongsTo<MenuItem, $this>
     */
    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'menu_item_id' => 'integer',
            'kitchen_id' => 'integer',
            'byte_size' => 'integer',
            'disabled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
