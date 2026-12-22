<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresDatesInUtc;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * 登録のリンク（設計書 §10-3・§11-4）。登録か、運営者の招待で 1 行。使ったら used_at を立てる。
 * 招待の行は invited_by_operator_id を持ち、同意（consent_*）は NULL（パスワードを決めるときに取る）。
 * token_hash は App\Support\Crypto\Tokens::hash で作った値。トークンそのものは置かない。
 * 書き換えないので updated_at を持たない。一括で埋められる列は無い。
 *
 * @property int $id
 * @property string $email
 * @property string $token_hash
 * @property string|null $consent_version
 * @property CarbonImmutable|null $consent_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 * @property CarbonImmutable $created_at
 * @property int|null $invited_by_operator_id
 * @property string|null $kitchen_name
 */
#[Hidden(['token_hash'])]
class KitchenSignup extends Model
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
            'consent_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
