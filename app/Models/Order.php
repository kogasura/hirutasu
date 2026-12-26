<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Order\CaptureStatus;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\ReceiptNumber;
use App\Domain\Order\RefundStatus;
use App\Models\Concerns\BelongsToKitchen;
use App\Models\Concerns\GuardsStateColumns;
use App\Models\Concerns\StoresDatesInUtc;
use App\Models\Contracts\HasStateColumns;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 注文（設計書 §10-3・§5-3・§12-1）。「現場 × 店」の行で、店の文脈で絞って引く（§11-2 の 1）。
 * 公開の経路と運営者の引きで scope を外すのは、#[UnscopedAccess] を付けた App\Services の決まったクラスだけ（M3 の計画 A-4）。
 * 店 A の QR から店 B のお弁当の日に入れないのは、表の複合 FK が守る（P-6）。
 * お金は円の整数（税込）。access_token_hash は完了画面のトークンのハッシュだけ（お弁当の日から 200 日で NULL・§10-5）。
 * 一括で埋められる列は無い。書くのは Service から forceFill で行う。
 * 状態の列（stateColumns）は StateWrites::run の中でしか書き換えられない（§11-2 の 7）。
 *
 * @property int $id
 * @property int $service_day_id
 * @property int $site_id
 * @property int $kitchen_id
 * @property OrderStatus $status
 * @property CarbonImmutable $hold_expires_at
 * @property string|null $checkout_session_id
 * @property bool $livemode
 * @property string|null $payment_intent_id
 * @property string|null $access_token_hash
 * @property int|null $receipt_no お弁当の日の中の連番
 * @property string|null $receipt_code 現場 × 店の記号の写し（D-80 より前の注文と、組に記号が無いときの注文は null）
 * @property int|null $receipt_seq 現場 × 店の組の通し番号（同上）
 * @property int $amount
 * @property RefundStatus|null $refund_status
 * @property string|null $refund_id
 * @property CaptureStatus|null $capture_status
 * @property CarbonImmutable|null $captured_at 代金を確定した時刻
 * @property CarbonImmutable|null $capture_before 仮押さえの期限
 * @property string $site_name_snapshot
 * @property int $site_prefecture_snapshot
 * @property string $site_address_snapshot
 * @property int $seller_id
 * @property string $stripe_account_id
 * @property CarbonImmutable|null $paid_at
 * @property string $notice_consent_version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Collection<int, OrderLine> $lines
 */
#[Hidden(['access_token_hash'])]
#[UseEloquentBuilder(StateGuardedBuilder::class)]
class Order extends Model implements HasStateColumns
{
    use BelongsToKitchen, GuardsStateColumns, StoresDatesInUtc;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 一括では埋めない */
    protected $fillable = [];

    public function stateColumns(): array
    {
        return ['status', 'refund_status', 'receipt_no', 'receipt_code', 'receipt_seq', 'paid_at', 'refund_id', 'capture_status', 'captured_at', 'capture_before'];
    }

    /**
     * 画面とメールに出す受取番号（「A-0123」）。まだ振っていなければ null。
     */
    public function receiptNumber(): ?string
    {
        return $this->receipt_no === null ? null : ReceiptNumber::format($this->receipt_no, $this->receipt_code, $this->receipt_seq);
    }

    /**
     * @return HasMany<OrderLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'service_day_id' => 'integer',
            'site_id' => 'integer',
            'kitchen_id' => 'integer',
            'status' => OrderStatus::class,
            'hold_expires_at' => 'immutable_datetime',
            'livemode' => 'boolean',
            'receipt_no' => 'integer',
            'receipt_seq' => 'integer',
            'amount' => 'integer',
            'refund_status' => RefundStatus::class,
            'capture_status' => CaptureStatus::class,
            'captured_at' => 'immutable_datetime',
            'capture_before' => 'immutable_datetime',
            'site_prefecture_snapshot' => 'integer',
            'seller_id' => 'integer',
            'paid_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
