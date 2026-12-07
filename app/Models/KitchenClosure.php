<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToKitchen;
use App\Models\Concerns\StoresDatesInUtc;
use App\Models\Concerns\WritesJstDates;
use Carbon\CarbonImmutable;
use Database\Factories\KitchenClosureFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * 店の日ごとの例外（設計書 §10-3・§6-2 K-9・Q-04・D-63）。表の名前は前の「休業日」のまま。
 * 毎週の決まり（kitchens.business_weekdays）と違う日だけを持つ。is_open が false なら臨時休業、true なら臨時営業。
 * 毎週の決まりを後から変えると、決まりと同じになった行が残ることがある（害は無い。営業かは BusinessDay が例外を正にして決める）。
 * 店の持ち物で、店の文脈で絞って引く（§11-2 の 1）。
 * date は JST の日付。'Y-m-d' の字はそのまま、時刻は JST の日付にして書く（WritesJstDates）。
 * 行を変えたときの時刻は監査に残すので、updated_at を持たない。書くのは Service から forceFill で行う。
 *
 * @property int $id
 * @property int $kitchen_id
 * @property CarbonImmutable $date
 * @property bool $is_open
 * @property CarbonImmutable $created_at
 */
class KitchenClosure extends Model
{
    use BelongsToKitchen;

    /** @use HasFactory<KitchenClosureFactory> */
    use HasFactory, StoresDatesInUtc, WritesJstDates;

    public const UPDATED_AT = null;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 一括では埋めない */
    protected $fillable = [];

    /**
     * @return Attribute<never, mixed>
     */
    protected function date(): Attribute
    {
        return self::jstDate();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kitchen_id' => 'integer',
            'date' => 'immutable_date',
            'is_open' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }
}
