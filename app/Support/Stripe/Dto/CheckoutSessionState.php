<?php

declare(strict_types=1);

namespace App\Support\Stripe\Dto;

/**
 * 引いた（または閉じた）決済画面の今の状態。customer_details は持たない。
 */
final readonly class CheckoutSessionState
{
    /**
     * @param  string  $status  open・complete・expired
     * @param  string  $paymentStatus  paid・unpaid・no_payment_required
     * @param  ?int  $amountTotal  合計（円）
     */
    public function __construct(
        public string $id,
        public string $status,
        public string $paymentStatus,
        public ?string $paymentIntentId,
        public ?int $amountTotal,
        public ?string $currency,
    ) {}
}
