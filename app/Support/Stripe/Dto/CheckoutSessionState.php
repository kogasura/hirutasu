<?php

declare(strict_types=1);

namespace App\Support\Stripe\Dto;

/**
 * 引いた（または閉じた）決済画面の今の状態。customer_details から持つのは、注文完了のメールの宛先だけ（payer・D-79）。
 */
final readonly class CheckoutSessionState
{
    /**
     * @param  string  $status  open・complete・expired
     * @param  string  $paymentStatus  paid・unpaid・no_payment_required
     * @param  ?int  $amountTotal  合計（円）
     */
    public function __construct(
        public string $id, // @phpstan-ignore shipmonk.deadProperty.neverRead (Stripe の返事を写す。StripePhpGatewayTest が中身ごと比べる)
        public string $status,
        public string $paymentStatus,
        public ?string $paymentIntentId,
        public ?int $amountTotal,
        public ?string $currency,
        public ?PayerContact $payer = null,
    ) {}
}
