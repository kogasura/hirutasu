<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\ServiceDay\CutoffRule;
use App\Models\Concerns\GuardsStateColumns;
use App\Models\Concerns\StoresDatesInUtc;
use App\Models\Contracts\HasStateColumns;
use Carbon\CarbonImmutable;
use Database\Factories\KitchenFactory;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 店（設計書 §10-3・§5-3・§6-2 K-3・K-7・K-9・§6-1 O-21）。
 * 行はオーナーがパスワードを決めたときに DRAFT で作る（§11-4）。
 * 一括で埋められる列は無い。書くのは Service から forceFill で行う。
 * 状態の列（stateColumns）は StateWrites::run の中でしか書き換えられない（§11-2 の 7）。
 *
 * @property int $id
 * @property string $name
 * @property KitchenStatus $status
 * @property ApprovedVia|null $approved_via
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $suspended_at
 * @property string $notify_email
 * @property int|null $prefecture
 * @property string|null $address
 * @property string|null $phone
 * @property string|null $hours
 * @property string|null $closed_days_text
 * @property string|null $intro
 * @property list<string>|null $notify_emails_cc
 * @property int $business_weekdays
 * @property int $cutoff_days_before
 * @property int $cutoff_minute
 * @property int $image_quota
 * @property string|null $permit_no
 * @property CarbonImmutable|null $permit_expires_on
 * @property string|null $agreement_version
 * @property CarbonImmutable|null $agreement_signed_at
 * @property CarbonImmutable|null $insurance_confirmed_at
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseEloquentBuilder(StateGuardedBuilder::class)]
class Kitchen extends Model implements HasStateColumns
{
    use GuardsStateColumns;

    /** @use HasFactory<KitchenFactory> */
    use HasFactory, SoftDeletes, StoresDatesInUtc;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function stateColumns(): array
    {
        return ['status', 'approved_via', 'published_at', 'suspended_at', 'image_quota', 'deleted_at'];
    }

    /**
     * 店の締切の決まり（D-67）。列の値から作る。
     */
    public function cutoffRule(): CutoffRule
    {
        return new CutoffRule($this->cutoff_days_before, $this->cutoff_minute);
    }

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
            'prefecture' => 'integer',
            'notify_emails_cc' => 'array',
            'business_weekdays' => 'integer',
            'cutoff_days_before' => 'integer',
            'cutoff_minute' => 'integer',
            'image_quota' => 'integer',
            'permit_expires_on' => 'immutable_date',
            'agreement_signed_at' => 'immutable_date',
            'insurance_confirmed_at' => 'immutable_date',
            'deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
