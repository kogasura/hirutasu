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
 * 店の休業日（設計書 §10-3・§6-2 K-9・Q-04）。祝日・臨時休業だけを持つ（営業しない曜日は kitchens.business_weekdays）。
 * 店の持ち物で、店の文脈で絞って引く（§11-2 の 1）。
 * date は JST の日付。'Y-m-d' の字はそのまま、時刻は JST の日付にして書く（WritesJstDates）。
 * 足すか消すかだけで、書き換えない。だから updated_at を持たない。書くのは Service から forceFill で行う。
 *
 * @property int $id
 * @property int $kitchen_id
 * @property CarbonImmutable $date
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
            'created_at' => 'immutable_datetime',
        ];
    }
}
