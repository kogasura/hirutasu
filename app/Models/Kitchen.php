<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use Carbon\CarbonImmutable;
use Database\Factories\KitchenFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 店（設計書 §10-3・§5-3）。いまは認証に要る列だけを持つ。残りの列は後の PR で足す。
 * 行はオーナーがパスワードを決めたときに DRAFT で作る（§11-4）。
 * 一括で埋められる列は無い。書くのは Service から forceFill で行う。
 *
 * @property int $id
 * @property string $name
 * @property KitchenStatus $status
 * @property ApprovedVia|null $approved_via
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $suspended_at
 * @property string $notify_email
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class Kitchen extends Model
{
    /** @use HasFactory<KitchenFactory> */
    use HasFactory, SoftDeletes;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 状態の列は後の PR で守る。それまでも一括では埋めない */
    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => KitchenStatus::class,
            'approved_via' => ApprovedVia::class,
            'published_at' => 'immutable_datetime',
            'suspended_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
