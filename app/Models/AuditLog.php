<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Audit\ActorType;
use App\Models\Concerns\StoresDatesInUtc;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * 監査の行（設計書 §10-3）。足すだけで、書き換えも消しもしない。
 * 作るのは App\Services\Audit\AuditLogger だけ（$fillable を持たない）。
 *
 * @property int $id
 * @property ActorType $actor_type
 * @property int|null $actor_id
 * @property string $action
 * @property string|null $target_type
 * @property string|null $target_id
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 */
class AuditLog extends Model
{
    use StoresDatesInUtc;

    public const UPDATED_AT = null;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * クエリビルダーの一括の書き換えと消しも止める（updating・deleting の event を通らないため）。
     *
     * @param  Builder  $query
     * @return AuditLogBuilder<self>
     */
    public function newEloquentBuilder($query): AuditLogBuilder
    {
        /** @var AuditLogBuilder<self> $builder */
        $builder = new AuditLogBuilder($query);

        return $builder;
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('監査の行は書き換えられません。');
        });

        static::deleting(static function (): never {
            throw new LogicException('監査の行は消せません。');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'actor_type' => ActorType::class,
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
