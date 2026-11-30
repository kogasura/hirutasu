<?php

declare(strict_types=1);

// 助けの関数を、このファイルだけの名前空間に置く（Pest は全部の試験のファイルを 1 つのプロセスで読む）。

namespace Tests\Feature\Support\FakeStripeGatewayTest;

use App\Support\Stripe\Dto\CheckoutSessionCreated;
use App\Support\Stripe\Exceptions\InvalidWebhookEvent;
use App\Support\Stripe\Exceptions\StripeTimedOut;
use App\Support\Stripe\StripeGateway;
use Carbon\CarbonImmutable;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\FakeStripeGateway;

// Feature テストで StripeGateway の代わりに置く fake の約束を確かめる。本物との差が見逃しにならないように。

function fakeStripeEventPayload(): string
{
    return json_encode([
        'id' => 'evt_test_1',
        'object' => 'event',
        'type' => 'checkout.session.completed',
        'livemode' => false,
        'data' => ['object' => ['id' => 'cs_test_1', 'object' => 'checkout.session', 'metadata' => []]],
    ], JSON_THROW_ON_ERROR);
}

function fakeStripeCreateSession(StripeGateway $gateway): CheckoutSessionCreated
{
    return $gateway->createCheckoutSession(
        orderId: 42,
        lineItems: [['name' => 'からあげ弁当', 'unit_amount' => 650, 'quantity' => 1]],
        metadata: [],
        expiresAt: CarbonImmutable::parse('2026-12-07 01:31:00', 'UTC'),
        successUrl: 'https://hirutasu.example.jp/g/order/tok',
        cancelUrl: 'https://hirutasu.example.jp/g/qr',
    );
}

it('コンテナに置くと、呼び出しを記録し、積んだ物を順に返す', function (): void {
    $fake = FakeStripeGateway::install();
    $fake->willReturn('createCheckoutSession', new CheckoutSessionCreated('cs_test_queued', 'https://checkout.stripe.com/c/pay/cs_test_queued'))
        ->willThrow('createRefund', new StripeTimedOut('打ち切り'));

    $gateway = app(StripeGateway::class);

    expect($gateway)->toBe($fake)
        ->and(fakeStripeCreateSession($gateway)->id)->toBe('cs_test_queued')
        ->and(fakeStripeCreateSession($gateway)->url)->toStartWith('https://checkout.stripe.com/');
    expect(fn () => $gateway->createRefund(42, 'pi_test_1'))->toThrow(StripeTimedOut::class);
    expect($gateway->createRefund(42, 'pi_test_1')->status)->toBe('pending');

    $fake->assertCalled('createCheckoutSession', 2);
    $fake->assertCalled('createRefund', 2);
    $fake->assertNotCalled('expireCheckoutSession');
    $fake->assertQueueEmpty();
    expect($fake->calls('createCheckoutSession')[0]['orderId'])->toBe(42);
});

it('積んだ物が使われずに残っていれば、assertQueueEmpty が落ちる', function (): void {
    $fake = FakeStripeGateway::install();
    $fake->willThrow('createRefund', new StripeTimedOut('打ち切り'));

    expect(fn () => $fake->assertQueueEmpty())->toThrow(AssertionFailedError::class, 'createRefund');
});

it('StripeGateway に無い名前を積もうとしたら、黙って既定の物を返さずに止める', function (): void {
    $fake = FakeStripeGateway::install();

    expect(fn () => $fake->willReturn('createRefunds', new CheckoutSessionCreated('cs', 'https://x')))
        ->toThrow(LogicException::class, 'createRefunds')
        ->and(fn () => $fake->willThrow('expireSession', new StripeTimedOut('打ち切り')))
        ->toThrow(LogicException::class, 'expireSession');
});

it('本物と同じく、configured=false なら accountId は止める', function (): void {
    $fake = FakeStripeGateway::install(configured: false);

    expect($fake->isConfigured())->toBeFalse()
        ->and(fn () => $fake->accountId())->toThrow(LogicException::class, 'STRIPE_ACCOUNT_ID が空です。');
    expect(FakeStripeGateway::install()->accountId())->toBe('acct_fake_for_tests');
});

it('Webhook は、fake の秘密の署名で本物と同じ検証を通す', function (): void {
    $fake = FakeStripeGateway::install();
    $payload = fakeStripeEventPayload();

    expect($fake->constructWebhookEvent($payload, FakeStripeGateway::signatureFor($payload))->type)->toBe('checkout.session.completed');
    expect(fn () => $fake->constructWebhookEvent($payload, FakeStripeGateway::signatureFor($payload, time() - 600)))
        ->toThrow(InvalidWebhookEvent::class);
});
