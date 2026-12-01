<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Models\Operator;
use App\Models\Order;
use App\Models\Scopes\KitchenScope;
use App\Services\Audit\AuditLogger;
use App\Services\Guest\GuestOrderView;
use App\Support\Database\UnscopedAccess;
use Illuminate\Support\Facades\DB;

/**
 * 運営者が注文の領収書を開く（設計書 §6-1 O-22・M3 の計画 PR-13）。中身は注文者の完了画面の領収書（G-4 の (2)）と同じ。
 * 値は GuestOrderView が組む（出すかの決めも同じ: livemode=true の PAID だけ・計画 A-7・D-42 の 5）。
 * 店名は今の kitchens.name（注文の時の名前を写さない・ユーザーの決定 2026-12-01）。
 * 開いたら、1 つの tx で監査を 1 行書いてから値を戻す（OPERATOR・計画 A-16）。監査が書けなければ例外のまま戻さない。
 * metadata は書かない（PII と IP を置かない）。領収書の無い注文は、開いたことにせず監査も書かない。
 *
 * @phpstan-import-type Receipt from GuestOrderView
 */
#[UnscopedAccess(reason: '運営者は店の文脈の外で、全部の店の注文を引く（§11-2 の 2・計画 A-4）')]
final class OrderReceiptView
{
    public function __construct(
        private readonly GuestOrderView $orders,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * 注文の領収書。注文が無い・領収書の無い注文（試験の注文・PAID でない）なら null（呼ぶ側は理由を出し分けず 404 にする）。
     *
     * @return Receipt|null
     */
    public function open(Operator $operator, int $orderId): ?array
    {
        $order = Order::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->whereKey($orderId)
            ->first();

        if ($order === null) {
            return null;
        }

        return DB::transaction(function () use ($operator, $order): ?array {
            $receipt = $this->orders->present($order)['receipt'];

            if ($receipt === null) {
                return null;
            }

            $this->audit->write(
                ActorType::Operator,
                $operator->id,
                'order.receipt_viewed',
                'order',
                $order->id,
            );

            return $receipt;
        });
    }
}
