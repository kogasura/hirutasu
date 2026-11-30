<?php

declare(strict_types=1);

namespace App\Http\Resources\Guest;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 完了画面の読み直しの JSON（G-02・設計書 §13-3「API Resource で形を固定」・M3 の計画 PR-10a）。
 * 形は {"data": {"status": "<注文の状態>"}} だけ。読み直しは状態が PENDING でなくなったら画面を読み直すので、ほかの値を出さない
 * （受取番号・金額・明細は画面の HTML だけに出す）。
 */
final class OrderStatusResource extends JsonResource
{
    public function __construct(private readonly Order $order)
    {
        parent::__construct($order);
    }

    /**
     * @return array{status: string}
     */
    public function toArray(Request $request): array
    {
        return ['status' => $this->order->status->value];
    }
}
