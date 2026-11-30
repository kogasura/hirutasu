<?php

declare(strict_types=1);

namespace App\Support\Stripe\Dto;

/**
 * 作った決済画面（Checkout Session）。url へ 303 で移す。
 */
final readonly class CheckoutSessionCreated
{
    public function __construct(
        public string $id,
        public string $url,
    ) {}
}
