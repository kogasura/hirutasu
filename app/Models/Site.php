<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresDatesInUtc;
use Carbon\CarbonImmutable;
use Database\Factories\SiteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * 届け先の現場（設計書 §10-3・§6-1 O-1・O-1b・O-5）。運営の物で、店の文脈で絞らない（§10-1）。
 * 書くのは Service から forceFill で行う。
 *
 * @property int $id
 * @property string $name
 * @property int $prefecture
 * @property string $address
 * @property string|null $delivery_note
 * @property int $markup
 * @property bool $campaign_on
 * @property string|null $campaign_ends_on 終わりの日（JST の 'Y-m-d'）
 * @property CarbonImmutable|null $stopped_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class Site extends Model
{
    /** @use HasFactory<SiteFactory> */
    use HasFactory, StoresDatesInUtc;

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
            'campaign_on' => 'boolean',
            'stopped_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
