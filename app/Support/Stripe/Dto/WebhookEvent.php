<?php

declare(strict_types=1);

namespace App\Support\Stripe\Dto;

/**
 * 署名を確かめた Webhook のイベントの、ひるたすが使う項目だけ。
 * customer_details から持つのは、注文完了のメールの宛先だけ（payer・D-79・設計書 §12-1）。
 * 項目はイベントの種類で埋まる物が違い、使わない種類では null。
 *
 * - checkout.session.*: sessionId・orderId・app・env・paymentStatus・paymentIntentId・amountTotal・currency・payer
 * - refund.*: refundId・refundStatus・paymentIntentId・orderId・app・env（返金の metadata から）・amount（返金の額）
 * - charge.refunded: paymentIntentId・refundId（あれば）・amount（返金の累計 amount_refunded）
 */
final readonly class WebhookEvent
{
    /**
     * @param  ?int  $orderId  metadata の order_id（無ければ client_reference_id）。数の形でなければ null
     * @param  ?string  $app  metadata の app（この app の注文かを見る）
     * @param  ?string  $env  metadata の env（作った側の APP_ENV。この環境の注文かを見る・M3 の計画 A-20）
     * @param  ?int  $amountTotal  決済画面の合計（円）
     * @param  ?int  $amount  返金の額（円）
     */
    public function __construct(
        public string $id, // @phpstan-ignore shipmonk.deadProperty.neverRead (Stripe のイベントの ID。StripePhpGatewayTest が中身ごと比べる)
        public string $type,
        public bool $livemode,
        public ?string $sessionId = null,
        public ?int $orderId = null,
        public ?string $app = null,
        public ?string $env = null,
        public ?string $paymentStatus = null,
        public ?string $paymentIntentId = null,
        public ?int $amountTotal = null,
        public ?string $currency = null,
        public ?string $refundId = null,
        public ?string $refundStatus = null,
        public ?int $amount = null,
        public ?PayerContact $payer = null,
    ) {}
}
