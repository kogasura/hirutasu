<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToKitchen;
use App\Models\Concerns\StoresDatesInUtc;
use App\Models\Concerns\WritesJstDates;
use Carbon\CarbonImmutable;
use Database\Factories\DailyMenuFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 日替わりの品名（設計書 §10-3・§6-2 K-6・D-41）。日替わりの枠 × お弁当の日 → 品名。
 * 店の持ち物で、店の文脈で絞って引く（§11-2 の 1）。kitchen_id は枠の店と同じ（複合 FK）。
 * service_date は JST の日付。'Y-m-d' の字はそのまま、時刻は JST の日付にして書く（WritesJstDates）。
 * 指す枠が日替わりの枠（is_daily = true）であることは、表では縛らない（戻すときは、日替わりを書く Service で確かめる）。
 * 書くのは Service から forceFill で行う。
 * 日替わりは一旦なくした（D-53）。今はどの画面も Service も読まず書かない。表（と menu_items.is_daily）は戻すときに使うので残し、
 * モデルも表の形の試験（MenuModelsTest）のために残す。表を消すときは、モデルと factory も一緒に消す（Expand-Contract・別の PR）。
 *
 * @property int $id
 * @property int $menu_item_id
 * @property int $kitchen_id
 * @property CarbonImmutable $service_date
 * @property string $name
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class DailyMenu extends Model
{
    use BelongsToKitchen;

    /** @use HasFactory<DailyMenuFactory> */
    use HasFactory, StoresDatesInUtc, WritesJstDates;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 一括では埋めない */
    protected $fillable = [];

    /**
     * 日替わりの枠。枠を soft delete すると null になる。
     *
     * @return BelongsTo<MenuItem, $this>
     */
    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    /**
     * @return Attribute<never, mixed>
     */
    protected function serviceDate(): Attribute
    {
        return self::jstDate();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'menu_item_id' => 'integer',
            'kitchen_id' => 'integer',
            'service_date' => 'immutable_date',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
