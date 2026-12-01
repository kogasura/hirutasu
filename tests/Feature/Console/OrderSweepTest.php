<?php

declare(strict_types=1);

// 助けの関数を、このファイルだけの名前空間に置く（Pest は全部の試験のファイルを 1 つのプロセスで読む）。

namespace Tests\Feature\Console\OrderSweepTest;

use App\Domain\Audit\ActorType;
use App\Mail\AlertMail;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Stripe\Dto\CheckoutSessionCreated;
use App\Support\Stripe\Dto\CheckoutSessionState;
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
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\FakeStripeGateway;

uses(RefreshDatabase::class);

/*
| 期限切れの片付けと返金の拾い直し（設計書 §6-4 S-2・§9-6・§12-1・D-40・M3 の計画 PR-14）。
| hirutasu:order-sweep を artisan で回す。Stripe は FakeStripeGateway にして、呼んだ順と引数を assert する。
| Stripe を呼んでいる間に割り込む（時間を進める・別の経路が先に PAID にする）ときは、fake を包む物（sweepGateway）を置く。
| 注文の行は DB に直に足す（factory はまだ無い）。今の時刻は 2026-12-08 01:20（UTC）。注文の期限の既定は 01:10。
*/

const NOW = '2026-12-08 01:20:00';

/**
 * 注文の行を DB に直に足す（店・現場・QR・売り手・お弁当の日も作る）。既定は期限を過ぎた PENDING（決済画面あり）。id を返す。
 *
 * @param  array<string, mixed>  $overrides  注文の列
 * @param  array<string, mixed>  $day  お弁当の日の列
 */
function sweepOrder(array $overrides = [], array $day = []): int
{
    $kitchen = Kitchen::factory()->create();
    $site = Site::factory()->create();
    $seller = Seller::factory()->create();

    $dayId = DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => '2026-12-10',
        'cutoff_at' => '2026-12-09 03:00:00.000000',
        'created_at' => '2026-12-06 00:00:00.000000',
        'updated_at' => '2026-12-06 00:00:00.000000',
        ...$day,
    ]);

    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);

    return DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => 'PENDING',
        'hold_expires_at' => '2026-12-08 01:10:00.000000',
        'checkout_session_id' => 'cs_test_sweep_'.Str::random(12),
        'livemode' => false,
        'payment_intent_id' => null,
        'amount' => 1300,
        'site_name_snapshot' => $site->name,
        'site_prefecture_snapshot' => $site->prefecture,
        'site_address_snapshot' => $site->address,
        'seller_id' => $seller->id,
        'stripe_account_id' => 'acct_fake_for_tests',
        'access_token_hash' => hash('sha256', Str::random(16)),
        'notice_consent_version' => '2026-12-01',
        'created_at' => '2026-12-08 01:00:00.000000',
        'updated_at' => '2026-12-08 01:00:00.000000',
        ...$overrides,
    ]);
}

/**
 * 取り消して返金を頼み損ねた注文（拾い直しの対象）。最後の更新は 6 分前。
 *
 * @param  array<string, mixed>  $overrides
 */
function refundDueOrder(array $overrides = []): int
{
    return sweepOrder([
        'status' => 'CANCELED',
        'refund_status' => 'PENDING',
        'refund_id' => null,
        'payment_intent_id' => 'pi_test_'.Str::random(12),
        'updated_at' => '2026-12-08 01:14:00.000000',
        ...$overrides,
    ]);
}

/**
 * 注文の列を、cast を通さずに読む。
 *
 * @return array<string, mixed>
 */
function sweepRow(int $id): array
{
    $row = DB::table('orders')->where('id', $id)->first();
    assert($row !== null);

    return (array) $row;
}

/**
 * 注文の監査の行の [action, actor_type, metadata]（古い順）。
 *
 * @return list<array{0: string, 1: ActorType, 2: array<string, mixed>}>
 */
function sweepAudits(int $id): array
{
    /** @var list<array{0: string, 1: ActorType, 2: array<string, mixed>}> */
    return array_values(AuditLog::query()->where('target_type', 'order')->where('target_id', (string) $id)->orderBy('id')->get()
        ->map(static fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->metadata])->all());
}

function sweepState(string $id, string $status, string $paymentStatus = 'unpaid', ?string $intent = null): CheckoutSessionState
{
    return new CheckoutSessionState($id, $status, $paymentStatus, $intent, 1300, 'jpy');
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
        $id = sweepOrder(['checkout_session_id' => null]);

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 1 件')
            ->assertSuccessful();

        $this->stripe->assertNothingCalled();
        // 決済画面が無いので、払われていない。運営に知らせない
        Mail::assertNothingQueued();
        expect(sweepRow($id)['status'])->toBe('EXPIRED')
            ->and(sweepAudits($id))->toBe([
                ['order.expired', ActorType::Cron, ['detail' => ['status' => 'EXPIRED', 'session' => 'none']]],
            ]);
    });

    it('先に決済画面を閉じてから引き直し、閉じていれば EXPIRED にする（tx の外で呼ぶ）', function (): void {
        $id = sweepOrder(['checkout_session_id' => 'cs_test_sweep_closed']);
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
            ->and(sweepRow($id)['status'])->toBe('EXPIRED')
            ->and(sweepAudits($id))->toBe([
                ['order.expired', ActorType::Cron, ['detail' => ['status' => 'EXPIRED', 'session' => 'expired']]],
            ]);
        $this->stripe->assertQueueEmpty();
        // 決済画面が見えて閉じている。運営に知らせない
        Mail::assertNothingQueued();
    });

    it('期限の前の PENDING と、PENDING でない注文には触らない', function (): void {
        $fresh = sweepOrder(['hold_expires_at' => '2026-12-08 01:20:00.000001']);
        $paid = sweepOrder(['status' => 'PAID', 'receipt_no' => 1, 'paid_at' => '2026-12-08 01:05:00.000000']);
        $expired = sweepOrder(['status' => 'EXPIRED']);

        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        $this->stripe->assertNothingCalled();
        expect(sweepRow($fresh)['status'])->toBe('PENDING')
            ->and(sweepRow($paid)['status'])->toBe('PAID')
            ->and(sweepRow($expired)['status'])->toBe('EXPIRED')
            ->and(sweepRow($fresh)['updated_at'])->toBe('2026-12-08 01:00:00.000000');
    });

    it('払っている途中で閉じられなかったら（expire が断られる）、PENDING のまま列の後ろへ回し、払い終えたら PAID で受ける', function (): void {
        $id = sweepOrder(['checkout_session_id' => 'cs_test_sweep_3ds']);
        $this->stripe
            ->willThrow('expireCheckoutSession', new CheckoutExpireRejected('閉じるのを断られました。', 400))
            ->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_3ds', 'open'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('残した 1 件')
            ->assertSuccessful();

        expect(sweepRow($id))->toMatchArray([
            'status' => 'PENDING',
            'receipt_no' => null,
            'updated_at' => '2026-12-08 01:20:00.000000',
        ])->and(sweepAudits($id))->toBe([]);

        // 次の回: 払い終えていた
        $this->travel(1)->minutes();
        $this->stripe
            ->willThrow('expireCheckoutSession', new CheckoutExpireRejected('閉じるのを断られました。', 400))
            ->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_3ds', 'complete', 'paid', 'pi_test_sweep_3ds'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('支払い済み 1 件')
            ->assertSuccessful();

        $this->stripe->assertCalled('expireCheckoutSession', 2);
        $this->stripe->assertCalled('retrieveCheckoutSession', 2);
        $this->stripe->assertNotCalled('createRefund');
        $this->stripe->assertQueueEmpty();
        expect(sweepRow($id))->toMatchArray([
            'status' => 'PAID',
            'receipt_no' => 1,
            'payment_intent_id' => 'pi_test_sweep_3ds',
            'checkout_session_id' => 'cs_test_sweep_3ds',
        ])->and(sweepAudits($id))->toBe([
            ['order.paid', ActorType::Cron, ['detail' => ['from' => 'PENDING', 'receiptNo' => 1]]],
        ]);
    });

    it('閉じたら払い済みで、お弁当の日がもう締めてあれば、支払いの経路が取り消して返金を頼む（CRON）', function (): void {
        $id = sweepOrder(['checkout_session_id' => 'cs_test_sweep_late'], ['status' => 'CLOSED']);
        $this->stripe
            ->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_late', 'complete', 'paid', 'pi_test_sweep_late'))
            ->willReturn('createRefund', new RefundResult('re_test_sweep_late', 'pending'));

        // 取り消して返金を頼んだ注文は、支払い済みと分けて数える
        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 0 件・支払い済み 0 件・取り消して返金 1 件・残した 0 件')
            ->assertSuccessful();

        expect($this->stripe->calls('createRefund'))->toBe([['orderId' => $id, 'paymentIntentId' => 'pi_test_sweep_late']])
            ->and(sweepRow($id))->toMatchArray([
                'status' => 'CANCELED',
                'refund_status' => 'PENDING',
                'refund_id' => 're_test_sweep_late',
                'payment_intent_id' => 'pi_test_sweep_late',
            ])
            ->and(array_map(static fn (array $audit): array => [$audit[0], $audit[1]], sweepAudits($id)))->toBe([
                ['order.canceled', ActorType::Cron],
                ['order.refund_requested', ActorType::Cron],
            ]);
    });

    it('閉じている間に別の経路が先に PAID にしていたら、EXPIRED の更新は影響行数 0 で何もしない', function (): void {
        $id = sweepOrder(['checkout_session_id' => 'cs_test_sweep_race']);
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
            ->expectsOutputToContain('先に変わっていた 1 件')
            ->assertSuccessful();

        expect(sweepRow($id))->toMatchArray(['status' => 'PAID', 'receipt_no' => 1])
            ->and(sweepAudits($id))->toBe([]);
    });

    it('詰まった 1 件で時間を使い切らない: 打ち切りの時刻を過ぎたら次を始めず、詰まった注文は列の後ろへ回す', function (): void {
        $stuck = sweepOrder(['checkout_session_id' => 'cs_test_sweep_stuck', 'updated_at' => '2026-12-08 01:00:00.000000']);
        $next = sweepOrder(['checkout_session_id' => 'cs_test_sweep_next', 'updated_at' => '2026-12-08 01:00:00.000001']);
        $stalls = 1;
        $this->stripe->willThrow('expireCheckoutSession', new StripeTimedOut('Stripe から返事がありません。'));
        sweepGateway($this->stripe, function () use (&$stalls): void {
            if ($stalls-- > 0) {
                // Stripe が返事をせず、打ち切り（50 秒）を越えた
                $this->travel(55)->seconds();
            }
        });

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('失敗 1 件・返金の頼み直し 0 件（打ち切りました）')
            ->assertSuccessful();

        expect(array_column($this->stripe->calls('expireCheckoutSession'), 'sessionId'))->toBe(['cs_test_sweep_stuck'])
            ->and(sweepRow($stuck))->toMatchArray(['status' => 'PENDING', 'updated_at' => '2026-12-08 01:20:55.000000'])
            ->and(sweepRow($next))->toMatchArray(['status' => 'PENDING', 'updated_at' => '2026-12-08 01:00:00.000001']);

        // 次の回: 後ろへ回した注文より先に、残った注文を見る
        $this->travel(5)->seconds();
        $this->stripe
            ->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_next', 'expired'))
            ->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_stuck', 'expired'));

        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        expect(array_column($this->stripe->calls('expireCheckoutSession'), 'sessionId'))
            ->toBe(['cs_test_sweep_stuck', 'cs_test_sweep_next', 'cs_test_sweep_stuck'])
            ->and(sweepRow($next)['status'])->toBe('EXPIRED')
            ->and(sweepRow($stuck)['status'])->toBe('EXPIRED');
    });

    it('完了なのに未払いなら、PENDING のまま列の後ろへ回す', function (): void {
        $id = sweepOrder(['checkout_session_id' => 'cs_test_sweep_unpaid']);
        $this->stripe->willReturn('retrieveCheckoutSession', sweepState('cs_test_sweep_unpaid', 'complete', 'unpaid'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('残した 1 件')
            ->assertSuccessful();

        $this->stripe->assertCalled('expireCheckoutSession');
        $this->stripe->assertCalled('retrieveCheckoutSession');
        $this->stripe->assertQueueEmpty();
        expect(sweepRow($id))->toMatchArray([
            'status' => 'PENDING',
            'receipt_no' => null,
            'updated_at' => '2026-12-08 01:20:00.000000',
        ])->and(sweepAudits($id))->toBe([]);
        Mail::assertNothingQueued();
    });

    it('閉じた後に引き直すのが通らなければ、失敗として PENDING のまま列の後ろへ回す', function (): void {
        $id = sweepOrder(['checkout_session_id' => 'cs_test_sweep_retrieve']);
        $this->stripe->willThrow('retrieveCheckoutSession', new StripeTimedOut('Stripe から返事がありません。'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('失敗 1 件')
            ->assertSuccessful();

        expect($this->stripe->calls('expireCheckoutSession'))->toBe([['sessionId' => 'cs_test_sweep_retrieve']])
            ->and($this->stripe->calls('retrieveCheckoutSession'))->toBe([['sessionId' => 'cs_test_sweep_retrieve']])
            ->and(sweepRow($id))->toMatchArray(['status' => 'PENDING', 'updated_at' => '2026-12-08 01:20:00.000000'])
            ->and(sweepAudits($id))->toBe([]);
        $this->stripe->assertQueueEmpty();
    });

    it('決済画面が今の鍵から見えない（:dataset が resource_missing）なら、EXPIRED にして運営にアラートを 1 回出し、次の回から呼ばない', function (string $method): void {
        $id = sweepOrder(['checkout_session_id' => 'cs_test_sweep_missing']);
        $this->stripe->willThrow($method, new StripeRequestFailed('Stripe が要求を断りました。', 404, 'resource_missing'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 1 件・支払い済み 0 件・取り消して返金 0 件・残した 0 件・先に変わっていた 0 件・失敗 0 件')
            ->assertSuccessful();

        // 次の回: もう PENDING でないので引かない（毎分 Stripe を呼び続けない）
        $this->travel(1)->minutes();
        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        $this->stripe->assertCalled('expireCheckoutSession', 1);
        $this->stripe->assertCalled('retrieveCheckoutSession', $method === 'expireCheckoutSession' ? 0 : 1);
        $this->stripe->assertQueueEmpty();
        expect(sweepRow($id)['status'])->toBe('EXPIRED')
            ->and(sweepAudits($id))->toBe([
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
        '引き直す（retrieve）' => ['retrieveCheckoutSession'],
    ]);

    it('決済画面が見えなくても、閉じている間に別の経路が先に PAID にしていたら、EXPIRED にせずアラートも出さない', function (): void {
        $id = sweepOrder(['checkout_session_id' => 'cs_test_sweep_missing_race']);
        sweepGateway($this->stripe, function (string $method) use ($id): void {
            if ($method === 'expireCheckoutSession') {
                // Webhook が先に PAID にした
                DB::table('orders')->where('id', $id)->update([
                    'status' => 'PAID',
                    'receipt_no' => 1,
                    'paid_at' => '2026-12-08 01:19:59.000000',
                ]);

                throw new StripeRequestFailed('Stripe が要求を断りました。', 404, 'resource_missing');
            }
        });

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 0 件・支払い済み 0 件・取り消して返金 0 件・残した 0 件・先に変わっていた 1 件・失敗 0 件')
            ->assertSuccessful();

        Mail::assertNothingQueued();
        expect(sweepRow($id))->toMatchArray(['status' => 'PAID', 'receipt_no' => 1])
            ->and(sweepAudits($id))->toBe([]);
    });

    it('resource_missing でない Stripe の断り（鍵の誤りなど）は、失敗として PENDING のまま列の後ろへ回す', function (): void {
        $id = sweepOrder(['checkout_session_id' => 'cs_test_sweep_denied']);
        $this->stripe->willThrow('expireCheckoutSession', new StripeRequestFailed('Stripe が要求を断りました。', 401, 'api_key_expired'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 0 件・支払い済み 0 件・取り消して返金 0 件・残した 0 件・先に変わっていた 0 件・失敗 1 件')
            ->assertSuccessful();

        $this->stripe->assertCalled('expireCheckoutSession', 1);
        $this->stripe->assertNotCalled('retrieveCheckoutSession');
        expect(sweepRow($id))->toMatchArray(['status' => 'PENDING', 'updated_at' => '2026-12-08 01:20:00.000000'])
            ->and(sweepAudits($id))->toBe([]);
    });

    it('Stripe 以外の例外は報告して失敗とし、PENDING のまま列の後ろへ回して次の注文へ進む', function (): void {
        Exceptions::fake();
        $broken = sweepOrder(['checkout_session_id' => 'cs_test_sweep_broken', 'updated_at' => '2026-12-08 01:00:00.000000']);
        $next = sweepOrder(['checkout_session_id' => null, 'updated_at' => '2026-12-08 01:00:00.000001']);
        sweepGateway($this->stripe, function (string $method): void {
            if ($method === 'retrieveCheckoutSession') {
                throw new RuntimeException('DB の接続が切れました。');
            }
        });

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 1 件・支払い済み 0 件・取り消して返金 0 件・残した 0 件・先に変わっていた 0 件・失敗 1 件')
            ->assertSuccessful();

        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'DB の接続が切れました。');
        expect(sweepRow($broken))->toMatchArray(['status' => 'PENDING', 'updated_at' => '2026-12-08 01:20:00.000000'])
            ->and(sweepAudits($broken))->toBe([])
            ->and(sweepRow($next)['status'])->toBe('EXPIRED');
    });

    it('払い済みでも金額が注文と合わなければ PENDING のまま残し、次の回からは拾わない（アラートと監査は 1 回だけ）', function (): void {
        $id = sweepOrder(['checkout_session_id' => 'cs_test_sweep_mismatch']);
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
            ->expectsOutputToContain('期限切れ 0 件・支払い済み 0 件・取り消して返金 0 件・残した 0 件')
            ->assertSuccessful();

        $this->stripe->assertCalled('expireCheckoutSession', 1);
        $this->stripe->assertCalled('retrieveCheckoutSession', 1);
        $this->stripe->assertNotCalled('createRefund');
        $this->stripe->assertQueueEmpty();
        Mail::assertQueued(AlertMail::class, 1);
        expect(sweepRow($id))->toMatchArray(['status' => 'PENDING', 'receipt_no' => null, 'payment_intent_id' => null])
            ->and(sweepAudits($id))->toEqual([
                ['order.payment_amount_mismatch', ActorType::Cron, ['detail' => ['orderAmount' => 1300, 'amountTotal' => 999, 'currency' => 'jpy']]],
            ]);
    });

    it('1 回に 50 件まで。残りは次の回が拾う', function (): void {
        $ids = [];

        for ($i = 0; $i < 51; $i++) {
            $ids[] = sweepOrder([
                'checkout_session_id' => null,
                'updated_at' => sprintf('2026-12-08 01:00:%02d.000000', $i),
            ]);
        }

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('期限切れ 50 件')
            ->assertSuccessful();

        expect(DB::table('orders')->where('status', 'EXPIRED')->count())->toBe(50)
            ->and(sweepRow($ids[50])['status'])->toBe('PENDING');
    });

    it('Stripe の鍵がそろっていない間は Stripe を呼ばず、決済画面の ID が無い注文だけを EXPIRED にする', function (): void {
        $stripe = FakeStripeGateway::install(configured: false);
        $withoutSession = sweepOrder(['checkout_session_id' => null]);
        $withSession = sweepOrder();
        $refund = refundDueOrder();

        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        $stripe->assertNothingCalled();
        expect(sweepRow($withoutSession)['status'])->toBe('EXPIRED')
            ->and(sweepRow($withSession))->toMatchArray(['status' => 'PENDING', 'updated_at' => '2026-12-08 01:00:00.000000'])
            ->and(sweepRow($refund))->toMatchArray(['refund_status' => 'PENDING', 'refund_id' => null]);
    });
});

describe('返金の拾い直し', function (): void {
    it('依頼し損ねた返金（取消から 5 分）を 1 回頼み直し、結果と監査を書く（CRON）', function (): void {
        $id = refundDueOrder(['payment_intent_id' => 'pi_test_sweep_retry']);
        $this->stripe->willReturn('createRefund', new RefundResult('re_test_sweep_retry', 'pending'));

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('返金の頼み直し 1 件')
            ->assertSuccessful();

        expect($this->stripe->calls('createRefund'))->toBe([['orderId' => $id, 'paymentIntentId' => 'pi_test_sweep_retry']])
            ->and(sweepRow($id))->toMatchArray(['status' => 'CANCELED', 'refund_status' => 'PENDING', 'refund_id' => 're_test_sweep_retry'])
            ->and(sweepAudits($id))->toBe([
                ['order.refund_requested', ActorType::Cron, ['detail' => ['refundStatus' => 'PENDING']]],
            ]);
        Mail::assertNothingQueued();
    });

    it('取消から 5 分ちょうどは頼み直し、5 分たっていなければ待つ', function (): void {
        $due = refundDueOrder(['updated_at' => '2026-12-08 01:15:00.000000']);
        $recent = refundDueOrder(['updated_at' => '2026-12-08 01:15:00.000001']);

        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        expect(array_column($this->stripe->calls('createRefund'), 'orderId'))->toBe([$due])
            ->and(sweepRow($recent)['refund_id'])->toBeNull();
    });

    it(':dataset の注文は拾い直さない（Stripe を呼ばず、アラートも出さない）', function (array $overrides): void {
        $id = refundDueOrder($overrides);
        $before = sweepRow($id);

        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        $this->stripe->assertNothingCalled();
        expect(sweepRow($id))->toBe($before)
            ->and(sweepAudits($id))->toBe([]);
        Mail::assertNothingQueued();
    })->with([
        '返金が失敗した（FAILED・O-20 で人が片付ける）' => [['refund_status' => 'FAILED', 'refund_id' => 're_test_failed']],
        'もう頼んである（refund_id あり）' => [['refund_id' => 're_test_asked']],
        '返金が済んだ（SUCCEEDED）' => [['refund_status' => 'SUCCEEDED', 'refund_id' => 're_test_done']],
        '支払いの ID が無い（頼めない・アラートは取消のときに出た）' => [['payment_intent_id' => null]],
        '今と違う Stripe のアカウントで払われた（頼めない・アラートは取消のときに出た）' => [['stripe_account_id' => 'acct_other_account']],
        'PAID（返金するのは取り消した注文だけ）' => [['status' => 'PAID', 'receipt_no' => 1, 'paid_at' => '2026-12-08 01:05:00.000000']],
    ]);

    it('打ち切りの時刻を過ぎたら、次の返金を頼まない', function (): void {
        $first = refundDueOrder(['updated_at' => '2026-12-08 01:14:00.000000']);
        $second = refundDueOrder(['updated_at' => '2026-12-08 01:14:00.000001']);
        $stalls = 1;
        sweepGateway($this->stripe, function () use (&$stalls): void {
            if ($stalls-- > 0) {
                // 1 件目の返金の依頼に時間がかかり、打ち切り（50 秒）を越えた
                $this->travel(55)->seconds();
            }
        });

        $this->artisan('hirutasu:order-sweep')
            ->expectsOutputToContain('返金の頼み直し 1 件（打ち切りました）')
            ->assertSuccessful();

        expect(array_column($this->stripe->calls('createRefund'), 'orderId'))->toBe([$first])
            ->and(sweepRow($first)['refund_id'])->not->toBeNull()
            ->and(sweepRow($second))->toMatchArray(['refund_id' => null, 'updated_at' => '2026-12-08 01:14:00.000001']);
    });

    it('頼み直しても通らなければ、返金待ちのまま列の後ろへ回し、5 分後にまた頼む', function (): void {
        $id = refundDueOrder();
        $this->stripe->willThrow('createRefund', new StripeTimedOut('Stripe から返事がありません。'));

        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        expect(sweepRow($id))->toMatchArray([
            'status' => 'CANCELED',
            'refund_status' => 'PENDING',
            'refund_id' => null,
            'updated_at' => '2026-12-08 01:20:00.000000',
        ]);

        // 4 分後はまだ頼まない。5 分後に頼む
        $this->travel(4)->minutes();
        $this->artisan('hirutasu:order-sweep')->assertSuccessful();
        $this->stripe->assertCalled('createRefund', 1);

        $this->travel(1)->minutes();
        $this->artisan('hirutasu:order-sweep')->assertSuccessful();
        $this->stripe->assertCalled('createRefund', 2);
        expect(sweepRow($id)['refund_id'])->not->toBeNull();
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
