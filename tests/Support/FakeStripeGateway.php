<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Stripe\Dto\CheckoutSessionCreated;
use App\Support\Stripe\Dto\CheckoutSessionState;
use App\Support\Stripe\Dto\PaymentIntentState;
use App\Support\Stripe\Dto\RefundResult;
use App\Support\Stripe\Dto\WebhookEvent;
use App\Support\Stripe\StripeGateway;
use App\Support\Stripe\StripePhpGateway;
use DateTimeInterface;
use LogicException;
use PHPUnit\Framework\Assert;
use Stripe\WebhookSignature;
use Throwable;

/**
 * Feature テストで StripeGateway の代わりに置く物。Stripe を呼ばず、呼び出しを記録する。
 *
 * - FakeStripeGateway::install() でコンテナに置く。
 * - 返す物・投げる物は willReturn / willThrow でメソッドごとに積む（積んだ順に 1 回ずつ使う）。
 *   積んでいなければ、決まった物（作った決済画面は open・返金は pending・確定は succeeded・解除は canceled・引いた支払いは requires_capture）を返す。
 * - Webhook は本物と同じ署名の検証を、WEBHOOK_SECRET で通す（signatureFor で見出しを作る）。
 * - 副作用は「呼んだこと」と引数で assert する（assertCalled・calls）。積んだ物を使い切ったかは assertQueueEmpty。
 * - 本物と同じく、configured=false のとき accountId は止める（isConfigured を見ずに読む誤りを通さない）。
 */
final class FakeStripeGateway implements StripeGateway
{
    public const string WEBHOOK_SECRET = 'whsec_fake_for_tests_only';

    /** @var list<array{method: string, args: array<string, mixed>}> */
    private array $calls = [];

    /** @var array<string, list<object>> */
    private array $queued = [];

    private int $sequence = 0;

    public function __construct(
        public bool $configured = true,
        public bool $live = false,
        public string $account = 'acct_fake_for_tests',
    ) {}

    public static function install(bool $configured = true, bool $live = false): self
    {
        $fake = new self($configured, $live);
        app()->instance(StripeGateway::class, $fake);

        return $fake;
    }

    /**
     * Stripe-Signature の見出しを、この fake の秘密で作る。$timestamp を古くすると「古い」署名になる。
     */
    public static function signatureFor(string $payload, ?int $timestamp = null): string
    {
        return WebhookSignature::generateSignatureHeader($payload, self::WEBHOOK_SECRET, $timestamp);
    }

    public function willReturn(string $method, object $result): self
    {
        $this->queued[self::gatewayMethod($method)][] = $result;

        return $this;
    }

    public function willThrow(string $method, Throwable $exception): self
    {
        $this->queued[self::gatewayMethod($method)][] = $exception;

        return $this;
    }

    /**
     * そのメソッドの呼び出しの引数（呼んだ順）。
     *
     * @return list<array<string, mixed>>
     */
    public function calls(string $method): array
    {
        return array_values(array_map(
            static fn (array $call): array => $call['args'],
            array_filter($this->calls, static fn (array $call): bool => $call['method'] === $method),
        ));
    }

    public function assertCalled(string $method, int $times = 1): void
    {
        Assert::assertCount($times, $this->calls($method), "{$method} を呼んだ回数が違います。");
    }

    public function assertNotCalled(string $method): void
    {
        $this->assertCalled($method, 0);
    }

    public function assertNothingCalled(): void
    {
        Assert::assertSame([], $this->calls, 'Stripe を呼ばないはずが、呼んでいます。');
    }

    /**
     * 積んだ物が全部使われたか（積んだのに呼ばれなかった、を見逃さない）。
     */
    public function assertQueueEmpty(): void
    {
        $left = array_keys(array_filter($this->queued, static fn (array $items): bool => $items !== []));

        Assert::assertSame([], $left, '積んだ物が使われずに残っています（'.implode('・', $left).'）。');
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function livemode(): bool
    {
        return $this->live;
    }

    public function accountId(): string
    {
        if (! $this->configured) {
            throw new LogicException('STRIPE_ACCOUNT_ID が空です。');
        }

        return $this->account;
    }

    public function createCheckoutSession(
        int $orderId,
        array $lineItems,
        array $metadata,
        DateTimeInterface $expiresAt,
        string $successUrl,
        string $cancelUrl,
    ): CheckoutSessionCreated {
        $this->record(__FUNCTION__, compact('orderId', 'lineItems', 'metadata', 'expiresAt', 'successUrl', 'cancelUrl'));
        $id = 'cs_test_fake_'.(++$this->sequence);

        return $this->next(__FUNCTION__, CheckoutSessionCreated::class)
            ?? new CheckoutSessionCreated($id, 'https://checkout.stripe.com/c/pay/'.$id);
    }

    public function expireCheckoutSession(string $sessionId): CheckoutSessionState
    {
        $this->record(__FUNCTION__, compact('sessionId'));

        return $this->next(__FUNCTION__, CheckoutSessionState::class)
            ?? new CheckoutSessionState($sessionId, 'expired', 'unpaid', null, null, 'jpy');
    }

    public function retrieveCheckoutSession(string $sessionId): CheckoutSessionState
    {
        $this->record(__FUNCTION__, compact('sessionId'));

        return $this->next(__FUNCTION__, CheckoutSessionState::class)
            ?? new CheckoutSessionState($sessionId, 'open', 'unpaid', null, null, 'jpy');
    }

    public function createRefund(int $orderId, string $paymentIntentId): RefundResult
    {
        $this->record(__FUNCTION__, compact('orderId', 'paymentIntentId'));

        return $this->next(__FUNCTION__, RefundResult::class)
            ?? new RefundResult('re_fake_'.(++$this->sequence), 'pending');
    }

    public function capturePayment(int $orderId, string $paymentIntentId, string $attempt): PaymentIntentState
    {
        $this->record(__FUNCTION__, compact('orderId', 'paymentIntentId', 'attempt'));

        return $this->next(__FUNCTION__, PaymentIntentState::class)
            ?? new PaymentIntentState($paymentIntentId, 'succeeded', null, 'jpy');
    }

    public function releaseAuthorization(int $orderId, string $paymentIntentId, string $attempt): PaymentIntentState
    {
        $this->record(__FUNCTION__, compact('orderId', 'paymentIntentId', 'attempt'));

        return $this->next(__FUNCTION__, PaymentIntentState::class)
            ?? new PaymentIntentState($paymentIntentId, 'canceled', null, 'jpy');
    }

    public function retrievePaymentIntent(string $paymentIntentId): PaymentIntentState
    {
        $this->record(__FUNCTION__, compact('paymentIntentId'));

        return $this->next(__FUNCTION__, PaymentIntentState::class)
            ?? new PaymentIntentState($paymentIntentId, 'requires_capture', null, 'jpy');
    }

    public function constructWebhookEvent(string $payload, string $signatureHeader): WebhookEvent
    {
        $this->record(__FUNCTION__, compact('payload', 'signatureHeader'));

        return $this->next(__FUNCTION__, WebhookEvent::class)
            ?? StripePhpGateway::parseWebhookEvent($payload, $signatureHeader, self::WEBHOOK_SECRET);
    }

    /**
     * StripeGateway に無い名前（書き間違い）を積もうとしたら止める。黙って既定の物を返さないため。
     */
    private static function gatewayMethod(string $method): string
    {
        if (! method_exists(StripeGateway::class, $method)) {
            throw new LogicException("StripeGateway に {$method} はありません。");
        }

        return $method;
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function record(string $method, array $args): void
    {
        $this->calls[] = ['method' => $method, 'args' => $args];
    }

    /**
     * 積んだ物を 1 つ取り出す。例外なら投げる。
     *
     * @template T of object
     *
     * @param  class-string<T>  $type
     * @return T|null
     */
    private function next(string $method, string $type): ?object
    {
        if (($this->queued[$method] ?? []) === []) {
            return null;
        }

        $next = array_shift($this->queued[$method]);

        if ($next instanceof Throwable) {
            throw $next;
        }

        if (! $next instanceof $type) {
            throw new LogicException("{$method} に積んだ物の型が違います（{$type} を積んでください）。");
        }

        return $next;
    }
}
