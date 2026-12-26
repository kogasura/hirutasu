<?php

declare(strict_types=1);

namespace App\Support\Stripe\Dto;

use Carbon\CarbonImmutable;

/**
 * 支払い（PaymentIntent）の今の状態（D-116）。
 */
final readonly class PaymentIntentState
{
    /**
     * @param  string  $status  requires_capture（仮押さえ中）・succeeded（確定済み）・canceled（解除済みか期限切れ）など
     * @param  ?int  $amount  額（円）
     * @param  ?CarbonImmutable  $captureBefore  仮押さえの期限（UTC）。retrievePaymentIntent のときだけ入る。Stripe の返事に無ければ null
     */
    public function __construct(
        public string $id,
        public string $status,
        public ?int $amount, // @phpstan-ignore shipmonk.deadProperty.neverRead (Stripe の返事を写す。StripePhpGatewayTest が中身ごと比べる)
        public ?string $currency, // @phpstan-ignore shipmonk.deadProperty.neverRead (同上)
        public ?CarbonImmutable $captureBefore = null,
    ) {}
}
