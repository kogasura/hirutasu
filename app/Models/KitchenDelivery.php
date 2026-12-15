<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToKitchen;
use App\Models\Concerns\StoresDatesInUtc;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * 届けた記録（設計書 K-11・§10-3）。お弁当の日 × 現場で 1 行。店の持ち物で、店の文脈で絞って引く（§11-2 の 1）。
 * 行があれば届けた後。取り消すと行を消す。書くのは App\Services\Kitchen\DayProgress だけ（forceFill）。
 *
 * @property int $id
 * @property int $service_day_id
 * @property int $kitchen_id
 * @property int $site_id
 * @property CarbonImmutable $delivered_at
 * @property int $delivered_by
 */
class KitchenDelivery extends Model
{
    use BelongsToKitchen, StoresDatesInUtc;

    public $timestamps = false;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 一括では埋めない */
    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'service_day_id' => 'integer',
            'kitchen_id' => 'integer',
            'site_id' => 'integer',
            'delivered_at' => 'immutable_datetime',
            'delivered_by' => 'integer',
        ];
    }
}
