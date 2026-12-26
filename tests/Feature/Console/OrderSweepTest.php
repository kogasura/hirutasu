<?php

declare(strict_types=1);

// 助けの関数を、このファイルだけの名前空間に置く（Pest は全部の試験のファイルを 1 つのプロセスで読む）。

namespace Tests\Feature\Console\OrderSweepTest;

use App\Domain\Audit\ActorType;
use App\Mail\AlertMail;
use App\Mail\Guest\OrderPaidMail;
use App\Models\Kitchen;
use App\Support\Stripe\Dto\CheckoutSessionCreated;
use App\Support\Stripe\Dto\CheckoutSessionState;
use App\Support\Stripe\Dto\PayerContact;
use App\Support\Stripe\Dto\PaymentIntentState;
use App\Support\Stripe\Dto\RefundResult;
use App\Support\Stripe\Dto\WebhookEvent;
use App\Support\Stripe\Exceptions\CheckoutExpireRejected;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\Exceptions\StripeTimedOut;
use App\Support\Stripe\StripeGateway;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Support\FakeStripeGateway;
use Tests\Support\SweepOrders;

uses(RefreshDatabase::class);

/*
| 期限切れの片付け（設計書 §6-4 S-2・§9-6・§12-1・D-40・M3 の計画 PR-14）。返金と解除の拾い直しは OrderSweepRetryTest。
| hirutasu:order-sweep を artisan で回す。Stripe は FakeStripeGateway にして、呼んだ順と引数を assert する。
| Stripe を呼んでいる間に割り込む（時間を進める・別の経路が先に PAID にする）ときは、fake を包む物（sweepGateway）を置く。
| 注文の行は SweepOrders で DB に直に足す（factory はまだ無い）。今の時刻は 2026-12-08 01:20（UTC）。注文の期限の既定は 01:10。
*/

const NOW = '2026-12-08 01:20:00';

function sweepState(string $id, string $status, string $paymentStatus = 'unpaid', ?string $intent = null): CheckoutSessionState
{
    return new CheckoutSessionState($id, $status, $paymentStatus, $intent, 1300, 'jpy', $intent === null ? null : new PayerContact('worker@example.jp', null));
}

/**
 * fake を包み、Stripe を呼ぶ前に $before（メソッドの名前と引数を受ける）を走らせる物をコンテナに置く。
 * 呼んだときのトランザクションの深さを $levels に残す（Stripe を呼んでいる間に tx を持たないことを見る）。
 *
 * @param  Closure(string, array<string, mixed>): void  $before
 * @param  list<int>  $levels
 */
function sweepGateway(FakeStripeGateway $fake, Closure $before, array &$levels = []): void
{
    $gateway = new class($fake, $before, $levels) implements StripeGateway
    {
        /**
         * @param  Closure(string, array<string, mixed>): void  $before
         * @param  list<int>  $levels
         */
        public function __construct(private FakeStripeGateway $fake, private Closure $before, private array &$levels) {}

        public function isConfigured(): bool
        {
            return $this->fake->isConfigured();
        }

        public function livemode(): bool
        {
            return $this->fake->livemode();
        }

        public function accountId(): string
        {
            return $this->fake->accountId();
        }

        public function createCheckoutSession(int $orderId, array $lineItems, array $metadata, DateTimeInterface $expiresAt, string $successUrl, string $cancelUrl): CheckoutSessionCreated
        {
            $this->enter(__FUNCTION__, compact('orderId'));

            return $this->fake->createCheckoutSession($orderId, $lineItems, $metadata, $expiresAt, $successUrl, $cancelUrl);
        }

        public function expireCheckoutSession(string $sessionId): CheckoutSessionState
        {
            $this->enter(__FUNCTION__, compact('sessionId'));

            return $this->fake->expireCheckoutSession($sessionId);
        }

        public function retrieveCheckoutSession(string $sessionId): CheckoutSessionState
        {
            $this->enter(__FUNCTION__, compact('sessionId'));

            return $this->fake->retrieveCheckoutSession($sessionId);
        }

        public function createRefund(int $orderId, string $paymentIntentId): RefundResult
        {
            $this->enter(__FUNCTION__, compact('orderId', 'paymentIntentId'));

            return $this->fake->createRefund($orderId, $paymentIntentId);
        }

        public function capturePayment(int $orderId, string $paymentIntentId, string $attempt): PaymentIntentState
        {
            $this->enter(__FUNCTION__, compact('orderId', 'paymentIntentId', 'attempt'));

            return $this->fake->capturePayment($orderId, $paymentIntentId, $attempt);
        }

        public function releaseAuthorization(int $orderId, string $paymentIntentId, string $attempt): PaymentIntentState
        {
            $this->enter(__FUNCTION__, compact('orderId', 'paymentIntentId', 'attempt'));

            return $this->fake->releaseAuthorization($orderId, $paymentIntentId, $attempt);
        }

        public function retrievePaymentIntent(string $paymentIntentId): PaymentIntentState
        {
            $this->enter(__FUNCTION__, compact('paymentIntentId'));

            return $this->fake->retrievePaymentIntent($paymentIntentId);
        }

        public function constructWebhookEvent(string $payload, string $signatureHeader): WebhookEvent
        {
            return $this->fake->constructWebhookEvent($payload, $signatureHeader);
        }

        /**
         * @param  array<string, mixed>  $args
         */
        private function enter(string $method, array $args): void
        {
            $this->levels[] = DB::transactionLevel();
            ($this->before)($method, $args);
        }
    };

    app()->instance(StripeGateway::class, $gateway);
}

/**
 * スケジュールから hirutasu:order-sweep を 1 つだけ取る。
 */
function sweepEvent(): Event
{
    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        fn (Event $event): bool => str_contains((string) $event->command, 'hirutasu:order-sweep'),
    ));

    expect($events)->toHaveCount(1);

    return $events[0];
}

beforeEach(function (): void {
    config(['hirutasu.alert_email' => 'alert@hirutasu.example.jp']);
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse(NOW, 'UTC'));
    $this->stripe = FakeStripeGateway::install();
});

describe('期限切れの片付け', function (): void {
    it('決済画面の ID が無い PENDING は、Stripe を呼ばずに EXPIRED にし、監査を 1 行書く（CRON）', function (): void {
        $id = SweepOrders::create(['checkout_session_id' => null]);

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 1 件')
            ->assertSuccessful();

        $this->stripe->assertNothingCalled();
        // 決済画面が無いので、払われていない。運営に知らせない
        Mail::assertNothingQueued();
        expect(SweepOrders::row($id)['status'])->toBe('EXPIRED')
            ->and(SweepOrders::audits($id))->toBe([
                ['order.expired', ActorType::Cron, ['detail' => ['status' => 'EXPIRED', 'session' => 'none']]],
            ]);
    });

    it('先に決済画面を閉じてから引き直し、閉じていれば EXPIRED にする（tx の外で呼ぶ）', function (): void {
        $id = SweepOrders::create(['checkout_session_id' => 'cs_test_sweep_closed']);
        $this->stripe->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_closed', 'expired'));
        $calls = [];
        $levels = [];
        // RefreshDatabase がテストを 1 つの tx で包むので、その深さを基準にする
        $outside = DB::transactionLevel();
        sweepGateway($this->stripe, function (string $method, array $args) use (&$calls): void {
            $calls[] = [$method, $args];
        }, $levels);

        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        expect($calls)->toBe([
            ['expireCheckoutSession', ['sessionId' => 'cs_test_sweep_closed']],
            ['retrieveCheckoutSession', ['sessionId' => 'cs_test_sweep_closed']],
        ])
            ->and($levels)->toBe([$outside, $outside])
            ->and(SweepOrders::row($id)['status'])->toBe('EXPIRED')
            ->and(SweepOrders::audits($id))->toBe([
                ['order.expired', ActorType::Cron, ['detail' => ['status' => 'EXPIRED', 'session' => 'expired']]],
            ]);
        $this->stripe->assertQueueEmpty();
        // 決済画面が見えて閉じている。運営に知らせない
        Mail::assertNothingQueued();
    });

    it('期限の前の PENDING と、PENDING でない注文には触らない', function (): void {
        $fresh = SweepOrders::create(['hold_expires_at' => '2026-12-08 01:20:00.000001']);
        $paid = SweepOrders::create(['status' => 'PAID', 'receipt_no' => 1, 'paid_at' => '2026-12-08 01:05:00.000000']);
        $expired = SweepOrders::create(['status' => 'EXPIRED']);

        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        $this->stripe->assertNothingCalled();
        expect(SweepOrders::row($fresh)['status'])->toBe('PENDING')
            ->and(SweepOrders::row($paid)['status'])->toBe('PAID')
            ->and(SweepOrders::row($expired)['status'])->toBe('EXPIRED')
            ->and(SweepOrders::row($fresh)['updated_at'])->toBe('2026-12-08 01:00:00.000000');
    });

    it('払っている途中で閉じられなかったら（expire が断られる）、PENDING のまま列の後ろへ回し、払い終えたら PAID で受ける', function (): void {
        $id = SweepOrders::create(['checkout_session_id' => 'cs_test_sweep_3ds']);
        $this->stripe
            ->willThrow('expireCheckoutSession', new CheckoutExpireRejected('閉じるのを断られました。', 400))
            ->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_3ds', 'open'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('残した 1 件')
            ->assertSuccessful();

        expect(SweepOrders::row($id))->toMatchArray([
            'status' => 'PENDING',
            'receipt_no' => null,
            'updated_at' => '2026-12-08 01:20:00.000000',
        ])->and(SweepOrders::audits($id))->toBe([]);

        // 次の回: 払い終えていた
        $this->travel(1)->minutes();
        $this->stripe
            ->willThrow('expireCheckoutSession', new CheckoutExpireRejected('閉じるのを断られました。', 400))
            ->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_3ds', 'complete', 'unpaid', 'pi_test_sweep_3ds'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('支払い済み 1 件')
            ->assertSuccessful();

        $this->stripe->assertCalled('expireCheckoutSession', 2);
        $this->stripe->assertCalled('retrieveCheckoutSession', 2);
        $this->stripe->assertNotCalled('createRefund');
        $this->stripe->assertQueueEmpty();
        expect(SweepOrders::row($id))->toMatchArray([
            'status' => 'PAID',
            'receipt_no' => 1,
            'payment_intent_id' => 'pi_test_sweep_3ds',
            'capture_status' => 'AUTHORIZED',
            'checkout_session_id' => 'cs_test_sweep_3ds',
        ])->and(SweepOrders::audits($id))->toBe([
            ['order.paid', ActorType::Cron, ['detail' => ['from' => 'PENDING', 'receiptNo' => 1, 'receiptNumber' => 'A-0001']]],
        ]);
        Mail::assertQueued(OrderPaidMail::class, 1);
    });

    it('閉じたら払い済みで、お弁当の日がもう締めてあれば、支払いの経路が取り消して返金を頼む（切り替え前の即時決済・CRON）', function (): void {
        $id = SweepOrders::create(['checkout_session_id' => 'cs_test_sweep_late'], ['status' => 'CLOSED']);
        $this->stripe
            ->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_late', 'complete', 'paid', 'pi_test_sweep_late'))
            ->willReturn('retrievePaymentIntent', new PaymentIntentState('pi_test_sweep_late', 'succeeded'))
            ->willReturn('createRefund', new RefundResult('re_test_sweep_late', 'pending'));

        // 取り消して返金を頼んだ注文は、支払い済みと分けて数える
        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 0 件・支払い済み 0 件・取り消し 1 件・残した 0 件')
            ->assertSuccessful();

        expect($this->stripe->calls('createRefund'))->toBe([['orderId' => $id, 'paymentIntentId' => 'pi_test_sweep_late']])
            ->and(SweepOrders::row($id))->toMatchArray([
                'status' => 'CANCELED',
                'refund_status' => 'PENDING',
                'refund_id' => 're_test_sweep_late',
                'payment_intent_id' => 'pi_test_sweep_late',
            ])
            ->and(array_map(static fn (array $audit): array => [$audit[0], $audit[1]], SweepOrders::audits($id)))->toBe([
                ['order.canceled', ActorType::Cron],
                ['order.refund_requested', ActorType::Cron],
            ]);
        Mail::assertNotQueued(OrderPaidMail::class);
    });

    it('閉じている間に別の経路が先に PAID にしていたら、EXPIRED の更新は影響行数 0 で何もしない（アラートも出さない）', function (): void {
        $id = SweepOrders::create(['checkout_session_id' => 'cs_test_sweep_race']);

        $this->stripe->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_race', 'expired'));

        sweepGateway($this->stripe, function (string $method) use ($id): void {
            if ($method === 'expireCheckoutSession') {
                // Webhook が先に PAID にした
                DB::table('orders')->where('id', $id)->update([
                    'status' => 'PAID',
                    'receipt_no' => 1,
                    'paid_at' => '2026-12-08 01:19:59.000000',
                ]);
            }
        });

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 0 件・支払い済み 0 件・取り消し 0 件・残した 0 件・先に変わっていた 1 件・失敗 0 件')
            ->assertSuccessful();

        Mail::assertNothingQueued();
        expect(SweepOrders::row($id))->toMatchArray(['status' => 'PAID', 'receipt_no' => 1])
            ->and(SweepOrders::audits($id))->toBe([]);
    });

    it('詰まった 1 件で時間を使い切らない: 打ち切りの時刻を過ぎたら次を始めず、詰まった注文は列の後ろへ回す', function (): void {
        $stuck = SweepOrders::create(['checkout_session_id' => 'cs_test_sweep_stuck', 'updated_at' => '2026-12-08 01:00:00.000000']);
        $next = SweepOrders::create(['checkout_session_id' => 'cs_test_sweep_next', 'updated_at' => '2026-12-08 01:00:00.000001']);
        $stalls = 1;
        $this->stripe->willThrow('expireCheckoutSession', new StripeTimedOut('Stripe から返事がありません。'));
        sweepGateway($this->stripe, function () use (&$stalls): void {
            if ($stalls-- > 0) {
                // Stripe が返事をせず、打ち切り（50 秒）を越えた
                $this->travel(55)->seconds();
            }
        });

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('失敗 1 件・返金と解除の頼み直し 0 件（打ち切りました）')
            ->assertSuccessful();

        expect(array_column($this->stripe->calls('expireCheckoutSession'), 'sessionId'))->toBe(['cs_test_sweep_stuck'])
            ->and(SweepOrders::row($stuck))->toMatchArray(['status' => 'PENDING', 'updated_at' => '2026-12-08 01:20:55.000000'])
            ->and(SweepOrders::row($next))->toMatchArray(['status' => 'PENDING', 'updated_at' => '2026-12-08 01:00:00.000001']);

        // 次の回: 後ろへ回した注文より先に、残った注文を見る
        $this->travel(5)->seconds();
        $this->stripe
            ->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_next', 'expired'))
            ->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_stuck', 'expired'));

        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        expect(array_column($this->stripe->calls('expireCheckoutSession'), 'sessionId'))
            ->toBe(['cs_test_sweep_stuck', 'cs_test_sweep_next', 'cs_test_sweep_stuck'])
            ->and(SweepOrders::row($next)['status'])->toBe('EXPIRED')
            ->and(SweepOrders::row($stuck)['status'])->toBe('EXPIRED');
    });

    it('完了でも PaymentIntent が仮押さえでも確定済みでもなければ、PENDING のまま列の後ろへ回す', function (): void {
        $id = SweepOrders::create(['checkout_session_id' => 'cs_test_sweep_unpaid']);
        $this->stripe->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_unpaid', 'complete', 'unpaid', 'pi_test_sweep_unpaid'))
            ->willReturn('retrievePaymentIntent', new PaymentIntentState('pi_test_sweep_unpaid', 'processing'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('残した 1 件')
            ->assertSuccessful();

        $this->stripe->assertCalled('expireCheckoutSession');
        $this->stripe->assertCalled('retrieveCheckoutSession');
        $this->stripe->assertQueueEmpty();
        expect(SweepOrders::row($id))->toMatchArray([
            'status' => 'PENDING',
            'receipt_no' => null,
            'updated_at' => '2026-12-08 01:20:00.000000',
        ])->and(SweepOrders::audits($id))->toBe([]);
        Mail::assertNothingQueued();
    });

    it('完了でも仮押さえが解けていれば（PaymentIntent が canceled）、EXPIRED にし、次の回から Stripe を呼ばない', function (): void {
        $id = SweepOrders::create(['checkout_session_id' => 'cs_test_sweep_released']);
        $this->stripe->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_released', 'complete', 'unpaid', 'pi_test_sweep_released'))
            ->willReturn('retrievePaymentIntent', new PaymentIntentState('pi_test_sweep_released', 'canceled'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 1 件')
            ->assertSuccessful();
        $this->travel(1)->minutes();
        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        $this->stripe->assertCalled('expireCheckoutSession', 1);
        $this->stripe->assertCalled('retrieveCheckoutSession', 1);
        $this->stripe->assertCalled('retrievePaymentIntent', 1);
        expect(SweepOrders::row($id))->toMatchArray(['status' => 'EXPIRED', 'receipt_no' => null, 'capture_status' => null])
            ->and(SweepOrders::audits($id))->toBe([
                ['order.expired', ActorType::Cron, ['detail' => ['status' => 'EXPIRED', 'session' => 'released']]],
            ]);
        Mail::assertNothingQueued();
    });

    it('決済画面が今の鍵から見えない（:dataset が resource_missing）なら、EXPIRED にして運営にアラートを 1 回出し、次の回から呼ばない', function (string $method): void {
        $id = SweepOrders::create(['checkout_session_id' => 'cs_test_sweep_missing']);
        $this->stripe->willThrow($method, new StripeRequestFailed('Stripe が要求を断りました。', 404, 'resource_missing'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 1 件・支払い済み 0 件・取り消し 0 件・残した 0 件・先に変わっていた 0 件・失敗 0 件')
            ->assertSuccessful();

        // 次の回: もう PENDING でないので引かない（毎分 Stripe を呼び続けない）
        $this->travel(1)->minutes();
        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        $this->stripe->assertCalled('expireCheckoutSession', 1);
        $this->stripe->assertCalled('retrieveCheckoutSession', $method === 'expireCheckoutSession' ? 0 : 1);
        $this->stripe->assertQueueEmpty();
        expect(SweepOrders::row($id)['status'])->toBe('EXPIRED')
            ->and(SweepOrders::audits($id))->toBe([
                ['order.expired', ActorType::Cron, ['detail' => ['status' => 'EXPIRED', 'session' => 'missing']]],
            ]);
        // ほかのアカウントや mode で払われていても見えないので、人が見る。2 回まわしてもアラートは 1 回だけ。
        // 件名と本文は注文 ID だけを出す（決済の ID を出さない）
        Mail::assertQueued(AlertMail::class, 1);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('alert@hirutasu.example.jp')
            && $mail->alertSubject === "決済画面が見えない注文を期限切れにしました（注文 {$id}）"
            && str_contains($mail->alertBody, "注文 {$id} は期限を過ぎましたが")
            && ! str_contains($mail->alertSubject.$mail->alertBody, 'cs_test_sweep_missing'));
    })->with([
        '閉じる（expire）' => ['expireCheckoutSession'],
    ]);

    it('resource_missing でない Stripe の断り（鍵の誤りなど）は、失敗として PENDING のまま列の後ろへ回す', function (): void {
        $id = SweepOrders::create(['checkout_session_id' => 'cs_test_sweep_denied']);
        $this->stripe->willThrow('expireCheckoutSession', new StripeRequestFailed('Stripe が要求を断りました。', 401, 'api_key_expired'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 0 件・支払い済み 0 件・取り消し 0 件・残した 0 件・先に変わっていた 0 件・失敗 1 件')
            ->assertSuccessful();

        $this->stripe->assertCalled('expireCheckoutSession', 1);
        $this->stripe->assertNotCalled('retrieveCheckoutSession');
        expect(SweepOrders::row($id))->toMatchArray(['status' => 'PENDING', 'updated_at' => '2026-12-08 01:20:00.000000'])
            ->and(SweepOrders::audits($id))->toBe([]);
    });

    it('Stripe 以外の例外は報告して失敗とし、PENDING のまま列の後ろへ回して次の注文へ進む', function (): void {
        Exceptions::fake();
        $broken = SweepOrders::create(['checkout_session_id' => 'cs_test_sweep_broken', 'updated_at' => '2026-12-08 01:00:00.000000']);
        $next = SweepOrders::create(['checkout_session_id' => null, 'updated_at' => '2026-12-08 01:00:00.000001']);
        sweepGateway($this->stripe, function (string $method): void {
            if ($method === 'retrieveCheckoutSession') {
                throw new RuntimeException('DB の接続が切れました。');
            }
        });

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 1 件・支払い済み 0 件・取り消し 0 件・残した 0 件・先に変わっていた 0 件・失敗 1 件')
            ->assertSuccessful();

        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'DB の接続が切れました。');
        expect(SweepOrders::row($broken))->toMatchArray(['status' => 'PENDING', 'updated_at' => '2026-12-08 01:20:00.000000'])
            ->and(SweepOrders::audits($broken))->toBe([])
            ->and(SweepOrders::row($next)['status'])->toBe('EXPIRED');
    });

    it('払い済みでも金額が注文と合わなければ PENDING のまま残し、次の回からは拾わない（アラートと監査は 1 回だけ）', function (): void {
        $id = SweepOrders::create(['checkout_session_id' => 'cs_test_sweep_mismatch']);
        $this->stripe->willReturn(
            'retrieveCheckoutSession',
            new CheckoutSessionState('cs_test_sweep_mismatch', 'complete', 'paid', 'pi_test_sweep_mismatch', 999, 'jpy'),
        );

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('残した 1 件')
            ->assertSuccessful();

        // 次の回: 同じ注文を引かない（Stripe を呼ばず、アラートも監査も増えない）
        $this->travel(1)->minutes();
        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 0 件・支払い済み 0 件・取り消し 0 件・残した 0 件')
            ->assertSuccessful();

        $this->stripe->assertCalled('expireCheckoutSession', 1);
        $this->stripe->assertCalled('retrieveCheckoutSession', 1);
        $this->stripe->assertNotCalled('createRefund');
        $this->stripe->assertQueueEmpty();
        Mail::assertQueued(AlertMail::class, 1);
        expect(SweepOrders::row($id))->toMatchArray(['status' => 'PENDING', 'receipt_no' => null, 'payment_intent_id' => null])
            ->and(SweepOrders::audits($id))->toEqual([
                ['order.payment_amount_mismatch', ActorType::Cron, ['detail' => ['orderAmount' => 1300, 'amountTotal' => 999, 'currency' => 'jpy']]],
            ]);
    });

    it('Stripe の鍵がそろっていない間は Stripe を呼ばず、決済画面の ID が無い注文だけを EXPIRED にする', function (): void {
        $stripe = FakeStripeGateway::install(configured: false);
        $withoutSession = SweepOrders::create(['checkout_session_id' => null]);
        $withSession = SweepOrders::create();
        $refund = SweepOrders::refundDue();

        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        $stripe->assertNothingCalled();
        expect(SweepOrders::row($withoutSession)['status'])->toBe('EXPIRED')
            ->and(SweepOrders::row($withSession))->toMatchArray(['status' => 'PENDING', 'updated_at' => '2026-12-08 01:00:00.000000'])
            ->and(SweepOrders::row($refund))->toMatchArray(['refund_status' => 'PENDING', 'refund_id' => null]);
    });
});

describe('払われない注文が続いたときの知らせ', function (): void {
    it('同じ現場 × 店で 9 件までは知らせず、10 件目の期限切れ（Webhook が先に EXPIRED にした物）で 1 通だけ積み、11 件目では増えない', function (): void {
        // 決済画面を閉じた直後、引き直す前に、Stripe の Webhook が届く注文
        $raced = 0;
        sweepGateway($this->stripe, function (string $method, array $args) use (&$raced): void {
            if ($method !== 'retrieveCheckoutSession') {
                return;
            }

            $this->stripe->willReturn('retrieveCheckoutSession', sweepState($args['sessionId'], 'expired'));

            if ($args['sessionId'] === 'cs_test_sweep_webhook') {
                $payload = (string) json_encode([
                    'id' => 'evt_test_sweep', 'object' => 'event', 'type' => 'checkout.session.expired', 'livemode' => false,
                    'data' => ['object' => [
                        'id' => $args['sessionId'],
                        'metadata' => ['app' => 'hirutasu', 'env' => 'testing', 'order_id' => (string) $raced],
                    ]],
                ]);
                $this->call('POST', '/stripe/webhook', server: [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_STRIPE_SIGNATURE' => FakeStripeGateway::signatureFor($payload),
                ], content: $payload)->assertOk();
            }
        });

        $first = SweepOrders::row(SweepOrders::create(['site_name_snapshot' => '見本の現場']));
        Kitchen::query()->whereKey($first['kitchen_id'])->update(['name' => '見本の弁当屋']);
        $same = array_intersect_key($first, array_flip(['service_day_id', 'site_id', 'kitchen_id', 'site_name_snapshot']));

        for ($i = 2; $i <= 9; $i++) {
            SweepOrders::create($same);
        }

        // 別の現場 × 店の期限切れは、合わせて数えない
        SweepOrders::create();

        $this->artisan('hirutasu:order-sweep')->expectsOutputToContain('期限切れ 10 件')->assertSuccessful();
        Mail::assertNothingQueued();

        $this->travel(1)->minutes();
        $raced = SweepOrders::create([...$same, 'checkout_session_id' => 'cs_test_sweep_webhook']);
        $this->artisan('hirutasu:order-sweep')->expectsOutputToContain('先に変わっていた 1 件')->assertSuccessful();

        expect(array_column(SweepOrders::audits($raced), 1))->toBe([ActorType::Webhook]);
        Mail::assertQueued(AlertMail::class, 1);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('alert@hirutasu.example.jp')
            && str_contains($mail->alertSubject, '見本の現場')
            && str_contains($mail->alertSubject, '見本の弁当屋')
            && str_contains($mail->alertBody, '直近 60 分に 10 件')
            && str_contains($mail->alertBody, '12/8（火）10:21'));

        $this->travel(1)->minutes();
        SweepOrders::create($same);
        $this->artisan('hirutasu:order-sweep')->expectsOutputToContain('期限切れ 1 件')->assertSuccessful();
        Mail::assertQueued(AlertMail::class, 1);
    });
});

describe('スケジュール', function (): void {
    it('毎分・外に出して（runInBackground）・重ねずに（ロック 2 分）動かす。queue:work の後に定義する', function (): void {
        $event = sweepEvent();

        expect($event->command)->toEndWith('hirutasu:order-sweep')
            ->and($event->expression)->toBe('* * * * *')
            ->and($event->runInBackground)->toBeTrue()
            ->and($event->withoutOverlapping)->toBeTrue()
            ->and($event->expiresAt)->toBe(2)
            ->and($event->evenInMaintenanceMode)->toBeFalse();

        $commands = array_map(static fn (Event $e): string => (string) $e->command, array_values(app(Schedule::class)->events()));
        $queue = array_key_first(array_filter($commands, static fn (string $c): bool => str_contains($c, 'queue:work')));
        $sweep = array_key_first(array_filter($commands, static fn (string $c): bool => str_contains($c, 'hirutasu:order-sweep')));
        expect($sweep)->toBeGreaterThan($queue);
    });

    it('成功したら order-sweep の心拍を打ち、失敗したら打たない。心拍の線は 5 分', function (): void {
        expect(config('hirutasu.heartbeats'))->toHaveKey('order-sweep', 5);

        sweepEvent()->finish(app(), 1);
        expect(DB::table('cron_heartbeats')->where('name', 'order-sweep')->count())->toBe(0);

        sweepEvent()->finish(app(), 0);
        expect(DB::table('cron_heartbeats')->where('name', 'order-sweep')->value('last_success_at'))
            ->toBe('2026-12-08 01:20:00.000000');
    });
});
