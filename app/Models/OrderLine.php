<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Menu\TaxCategory;
use App\Models\Concerns\StoresDatesInUtc;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * 注文の明細（設計書 §10-3・§6-5・D-28）。足すだけで、書き換えも消しもしない。
 * 品名・店の価格（unit_price）・売値（sale_price）・税の区分・率は、注文を作ったときの値の写し。
 * kitchen_id を持たない。店で絞るのは親の注文（Order）を引くときに行う。
 * 一括で埋められる列は無い。書くのは Service から forceFill で行う。
 *
 * @property int $id
 * @property int $order_id
 * @property int $menu_item_id
 * @property string $name
 * @property int $unit_price
 * @property int $sale_price
 * @property TaxCategory $tax_category
 * @property int $tax_rate
 * @property int $quantity
 * @property CarbonImmutable $created_at
 */
class OrderLine extends Model
{
    use StoresDatesInUtc;

    public const UPDATED_AT = null;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 一括では埋めない */
    protected $fillable = [];

    /**
     * クエリビルダーの一括の書き換えと消しも止める（updating・deleting の event を通らないため）。
     *
     * @param  Builder  $query
     * @return OrderLineBuilder<self>
     */
    public function newEloquentBuilder($query): OrderLineBuilder
    {
        /** @var OrderLineBuilder<self> $builder */
        $builder = new OrderLineBuilder($query);

        return $builder;
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('注文の明細は書き換えられません。');
        });

        static::deleting(static function (): never {
            throw new LogicException('注文の明細は消せません。');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'menu_item_id' => 'integer',
            'unit_price' => 'integer',
            'sale_price' => 'integer',
            'tax_category' => TaxCategory::class,
            'tax_rate' => 'integer',
            'quantity' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
