<?php

declare(strict_types=1);

namespace App\Support\Stripe;

use App\Support\Stripe\Dto\CheckoutSessionCreated;
use App\Support\Stripe\Dto\CheckoutSessionState;
use App\Support\Stripe\Dto\PaymentIntentState;
use App\Support\Stripe\Dto\RefundResult;
use App\Support\Stripe\Dto\WebhookEvent;
use App\Support\Stripe\Exceptions\AlreadyRefunded;
use App\Support\Stripe\Exceptions\CheckoutExpireRejected;
use App\Support\Stripe\Exceptions\InvalidWebhookEvent;
use App\Support\Stripe\Exceptions\StripeIdempotencyConflict;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\Exceptions\StripeTimedOut;
use DateTimeInterface;
use Illuminate\Container\Attributes\Bind;

/**
 * 運営の Stripe との出入り口（設計書 §12-1）。戻り値は SDK の物でなく、自前の DTO。
 * 呼んでいる間にトランザクションを持たない（呼ぶ側の決まり）。
 * テストでは Tests\Support\FakeStripeGateway に差し替える。
 */
#[Bind(StripePhpGateway::class)]
interface StripeGateway
{
    /** この app の印。決済画面と返金の metadata の app と、冪等キーの頭に入れる。 */
    public const string APP = 'hirutasu';

    /** 鍵・Webhook の秘密・アカウントの 3 つがそろっているか（そろっていなければ注文を受けない）。 */
    public function isConfigured(): bool;

    /** 今の鍵が live か（鍵の頭で決める）。鍵が無ければ false。 */
    public function livemode(): bool;

    /**
     * 今の Stripe のアカウント（acct_…）。注文の stripe_account_id に写す。
     *
     * @throws \LogicException STRIPE_ACCOUNT_ID が空のとき（先に isConfigured を見る）
     */
    public function accountId(): string;

    /**
     * 決済画面を作る。冪等キーは hirutasu:<APP_ENV>:checkout:<注文 ID>。支払い方法はカードだけ・通貨は円。
     * カードは仮押さえだけ（capture_method=manual・D-116）。確定は capturePayment、解除は releaseAuthorization。
     * client_reference_id は注文 ID。metadata には app・env（APP_ENV）・order_id を足す（$metadata の同じキーより優先）。支払い（PaymentIntent）の metadata にも同じ 3 つを入れる。
     *
     * @param  list<array{name: string, unit_amount: int, quantity: int}>  $lineItems  unit_amount は売値（円）
     * @param  array<string, string>  $metadata  kitchen_id・site_id・service_date など
     *
     * @throws StripeTimedOut
     * @throws StripeIdempotencyConflict
     * @throws StripeRequestFailed
     */
    public function createCheckoutSession(
        int $orderId,
        array $lineItems,
        array $metadata,
        DateTimeInterface $expiresAt,
        string $successUrl,
        string $cancelUrl,
    ): CheckoutSessionCreated;

    /**
     * 決済画面を閉じる。
     *
     * @throws CheckoutExpireRejected open でないなどで断られたとき
     * @throws StripeTimedOut
     * @throws StripeRequestFailed
     */
    public function expireCheckoutSession(string $sessionId): CheckoutSessionState;

    /**
     * 決済画面を引く。
     *
     * @throws StripeTimedOut
     * @throws StripeRequestFailed
     */
    public function retrieveCheckoutSession(string $sessionId): CheckoutSessionState;

    /**
     * 全額を返金する。冪等キーは hirutasu:<APP_ENV>:refund:<注文 ID>。metadata に app・env（APP_ENV）・order_id を入れる。
     *
     * @throws AlreadyRefunded
     * @throws StripeIdempotencyConflict
     * @throws StripeTimedOut
     * @throws StripeRequestFailed
     */
    public function createRefund(int $orderId, string $paymentIntentId): RefundResult;

    /**
     * 仮押さえの全額を確定する。冪等キーは hirutasu:<APP_ENV>:capture:<注文 ID>:<$attempt>。
     * 断られたとき（StripeRequestFailed）は、呼ぶ側が retrievePaymentIntent で今の状態を引いて決める。
     *
     * @param  string  $attempt  試行の印。頼み直すたびに変える（同じキーには、Stripe が失敗の返事も 24 時間返しうる）。2 回目は Stripe が状態で断るので、二重にはならない
     *
     * @throws StripeIdempotencyConflict
     * @throws StripeTimedOut
     * @throws StripeRequestFailed
     */
    public function capturePayment(int $orderId, string $paymentIntentId, string $attempt): PaymentIntentState;

    /**
     * 仮押さえを解除する（代金はいただかない）。冪等キーは hirutasu:<APP_ENV>:release:<注文 ID>:<$attempt>。
     * 断られたとき（StripeRequestFailed）は、呼ぶ側が retrievePaymentIntent で今の状態を引いて決める。
     *
     * @param  string  $attempt  試行の印。頼み直すたびに変える（同じキーには、Stripe が失敗の返事も 24 時間返しうる）。2 回目は Stripe が状態で断るので、二重にはならない
     *
     * @throws StripeIdempotencyConflict
     * @throws StripeTimedOut
     * @throws StripeRequestFailed
     */
    public function releaseAuthorization(int $orderId, string $paymentIntentId, string $attempt): PaymentIntentState;

    /**
     * 支払い（PaymentIntent）を、仮押さえの期限つきで引く。期限を広げて引くのを断られたら、期限なし（null）で引き直す。
     *
     * @throws StripeTimedOut
     * @throws StripeRequestFailed
     */
    public function retrievePaymentIntent(string $paymentIntentId): PaymentIntentState;

    /**
     * Webhook の生の本文と Stripe-Signature の見出しから、署名を確かめてイベントにする。
     *
     * @throws InvalidWebhookEvent 署名が無い・通らない・古い・本文がイベントの形でない
     * @throws \LogicException STRIPE_WEBHOOK_SECRET が空のとき（先に確かめて 503 を返す）
     */
    public function constructWebhookEvent(string $payload, string $signatureHeader): WebhookEvent;
}
