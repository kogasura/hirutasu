<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresDatesInUtc;
use Carbon\CarbonImmutable;
use Database\Factories\SiteQrFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 現場 × 店の QR（設計書 §10-3・§6-1 O-2）。運営の物なので BelongsToKitchen を付けない（§10-1）。
 * token_hash はトークンのハッシュだけ。NULL は止めた QR。
 * receipt_code は受取番号の頭に付ける記号（D-80）。QR を止めても出し直しても変えない。
 * 書くのは Service から forceFill で行う。
 *
 * @property int $id
 * @property int $site_id
 * @property int $kitchen_id
 * @property string|null $receipt_code
 * @property string|null $token_hash
 * @property CarbonImmutable|null $issued_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Hidden(['token_hash'])]
class SiteQr extends Model
{
    /** @use HasFactory<SiteQrFactory> */
    use HasFactory, StoresDatesInUtc;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 一括では埋めない */
    protected $fillable = [];

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return BelongsTo<Kitchen, $this>
     */
    public function kitchen(): BelongsTo
    {
        return $this->belongsTo(Kitchen::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'issued_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
