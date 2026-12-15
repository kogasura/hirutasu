<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\ServiceDay\ServiceDayStatus;
use App\Models\Concerns\BelongsToKitchen;
use App\Models\Concerns\GuardsStateColumns;
use App\Models\Concerns\StoresDatesInUtc;
use App\Models\Concerns\WritesJstDates;
use App\Models\Contracts\HasStateColumns;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * お弁当の日（設計書 §10-3・§5-3・§12-1）。店の持ち物で、店の文脈で絞って引く（§11-2 の 1）。
 * 行はその日の最初の注文の作成で作る。この行が、その店のその日の注文・支払い・取消・締めのロックの的。
 * service_date は JST の日付。'Y-m-d' の字はそのまま、時刻は JST の日付にして書く（WritesJstDates）。
 * cutoff_at は締切（UTC）。行を作るときに焼き込む（§6-5）。
 * accepted_at・cooked_at は、店が「承知しました」「作り終えました」を押した時刻（K-11・DayProgress）。まだなら null。
 * 一括で埋められる列は無い。書くのは Service から forceFill で行う。
 * 状態の列（stateColumns）は StateWrites::run の中でしか書き換えられない（§11-2 の 7）。
 *
 * @property int $id
 * @property int $kitchen_id
 * @property CarbonImmutable $service_date
 * @property ServiceDayStatus $status
 * @property CarbonImmutable $cutoff_at
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $cooked_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseEloquentBuilder(StateGuardedBuilder::class)]
class ServiceDay extends Model implements HasStateColumns
{
    use BelongsToKitchen, GuardsStateColumns, StoresDatesInUtc, WritesJstDates;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 一括では埋めない */
    protected $fillable = [];

    public function stateColumns(): array
    {
        return ['status', 'accepted_at', 'cooked_at'];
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
            'kitchen_id' => 'integer',
            'service_date' => 'immutable_date',
            'status' => ServiceDayStatus::class,
            'cutoff_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'cooked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
