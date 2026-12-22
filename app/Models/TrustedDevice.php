<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresDatesInUtc;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * 信じた端末（設計書 §10-3・D-105）。端末の cookie のトークンの HMAC（token_hash）を持つ。トークンそのものは持たない。
 * 持ち主は店のオーナーのログイン（kitchen_account_id）か運営者（operator_id）のどちらか 1 つ（DB の CHECK）。
 * 期限の列は持たない。last_used_at から config の日数（hirutasu.login_code.device_days）の間だけ生きている。
 * 作る・消す・延ばすのは App\Services\Auth\TrustedDevices だけ（一括で埋められる列は無い）。
 * 店の持ち物ではない（kitchen_id を持たない・BelongsToKitchen にしない）。
 *
 * @property int $id
 * @property int|null $kitchen_account_id
 * @property int|null $operator_id
 * @property string $token_hash
 * @property CarbonImmutable $last_used_at
 * @property CarbonImmutable $created_at
 */
#[Hidden(['token_hash'])]
class TrustedDevice extends Model
{
    use StoresDatesInUtc;

    public const UPDATED_AT = null;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kitchen_account_id' => 'integer',
            'operator_id' => 'integer',
            'last_used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
