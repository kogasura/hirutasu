<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Seller\AddressMode;
use App\Models\Concerns\StoresDatesInUtc;
use Carbon\CarbonImmutable;
use Database\Factories\SellerFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * 売り手の版（設計書 §10-3・§6-1 O-12・D-27）。足すだけで、書き換えも消しもしない。
 * 表記・承諾の通知・領収書は、今の版（current）から出す。
 * 運営の物で、店の文脈で絞らない（§10-1）。書くのは Service から forceFill で行う。
 *
 * @property int $id
 * @property string|null $legal_name
 * @property string $trade_name
 * @property string|null $supervisor_name
 * @property string|null $representative_name
 * @property AddressMode $address_mode
 * @property string|null $notice_address
 * @property string|null $notice_phone
 * @property string $email
 * @property string|null $invoice_registration_no
 * @property string|null $stripe_account_id
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable $created_at
 */
class Seller extends Model
{
    /** @use HasFactory<SellerFactory> */
    use HasFactory, StoresDatesInUtc;

    public const UPDATED_AT = null;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 一括では埋めない */
    protected $fillable = [];

    /**
     * その時刻に使う版（valid_from が時刻より前か同じで、いちばん新しい版）。無ければ null。
     * 同じ valid_from の版が 2 つあれば、後から足した方。
     */
    public static function current(DateTimeInterface $now): ?self
    {
        // 列は UTC で持つ。比べる値も UTC のマイクロ秒まで渡す
        $at = CarbonImmutable::instance($now)->utc()->format('Y-m-d H:i:s.u');

        return static::query()
            ->where('valid_from', '<=', $at)
            ->orderByDesc('valid_from')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * 通知用の住所と電話を画面に出す版か（出す設定で、住所と電話の両方がある）。
     */
    public function showsNoticeAddress(): bool
    {
        return $this->address_mode === AddressMode::Shown
            && $this->notice_address !== null
            && $this->notice_phone !== null;
    }

    /**
     * クエリビルダーの一括の書き換えと消しも止める（updating・deleting の event を通らないため）。
     *
     * @param  Builder  $query
     * @return SellerBuilder<self>
     */
    public function newEloquentBuilder($query): SellerBuilder
    {
        /** @var SellerBuilder<self> $builder */
        $builder = new SellerBuilder($query);

        return $builder;
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('売り手の版は書き換えられません。新しい版を足してください。');
        });

        static::deleting(static function (): never {
            throw new LogicException('売り手の版は消せません。');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'address_mode' => AddressMode::class,
            'valid_from' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
