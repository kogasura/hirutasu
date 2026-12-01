<?php

declare(strict_types=1);

// 助けの関数を、このファイルだけの名前空間に置く（Pest は全部の試験のファイルを 1 つのプロセスで読む）。

namespace Tests\Feature\Webhook\StripeWebhookEventsTest;

use App\Domain\Audit\ActorType;
use App\Mail\AlertMail;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Stripe\Exceptions\AlreadyRefunded;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeGateway;

uses(RefreshDatabase::class);

/*
| Stripe の Webhook の残りの 5 イベント（設計書 §12-1・§5-3・M3 の計画 PR-11b・A-16・A-20）。HTTP で POST /stripe/webhook を送る。
| - checkout.session.expired: PENDING の注文だけを EXPIRED にする。
| - refund.created・refund.updated・refund.failed・charge.refunded: 取り消した注文の refund_status を決める
|   （RefundRequester の「返金済み」の返事では決めず、このイベントで決める・2026-11-30 の決め）。
| Stripe は FakeStripeGateway にする（署名の検証は本物と同じ物）。注文の行は DB に直に足す。今の時刻は 2026-12-08 01:05（UTC）。
*/

const PI = 'pi_test_events_1';

const SESSION = 'cs_test_events_1';

const REFUND = 're_test_events_1';

/**
 * 注文の行を DB に直に足す（店・現場・QR・売り手・お弁当の日も作る）。既定は決済画面を作った PENDING の注文。id を返す。
 *
 * @param  array<string, mixed>  $overrides  注文の列
 */
function eventsOrder(array $overrides = []): int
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
    ]);

    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);

    return DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => 'PENDING',
        'hold_expires_at' => '2026-12-08 01:10:00.000000',
        'checkout_session_id' => SESSION,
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
 * 取り消して返金を待っている注文（CANCELED・refund_status=PENDING・PaymentIntent あり・返金の ID はまだ無い）。
 *
 * @param  array<string, mixed>  $overrides  注文の列
 */
function eventsCanceledOrder(array $overrides = []): int
{
    return eventsOrder([
        'status' => 'CANCELED',
        'refund_status' => 'PENDING',
        'payment_intent_id' => PI,
        ...$overrides,
    ]);
}

/**
 * Stripe が送る形のイベントの本文。
 *
 * @param  array<string, mixed>  $object  data.object
 */
function eventsPayload(string $type, array $object, bool $livemode = false): string
{
    return (string) json_encode([
        'id' => 'evt_test_events_1',
        'object' => 'event',
        'type' => $type,
        'livemode' => $livemode,
        'data' => ['object' => $object],
    ]);
}

/**
 * checkout.session.expired の本文。既定は注文 $orderId の決済画面の期限切れ。
 *
 * @param  array<string, mixed>  $session  決済画面の項目（上書き）
 */
function expiredPayload(int $orderId, array $session = [], bool $livemode = false): string
{
    return eventsPayload('checkout.session.expired', [
        'id' => SESSION,
        'object' => 'checkout.session',
        'status' => 'expired',
        'payment_status' => 'unpaid',
        'payment_intent' => null,
        'amount_total' => 1300,
        'currency' => 'jpy',
        'client_reference_id' => (string) $orderId,
        'metadata' => ['app' => 'hirutasu', 'env' => 'testing', 'order_id' => (string) $orderId],
        'customer_details' => null,
        ...$session,
    ], $livemode);
}

/**
 * refund.* の本文。既定は注文 $orderId の全額（1,300 円）の返金。metadata は RefundRequester が付ける形（app・env・order_id）。
 *
 * @param  array<string, mixed>  $refund  返金の項目（上書き）
 */
function refundPayload(int $orderId, string $type, string $status, array $refund = [], bool $livemode = false): string
{
    return eventsPayload($type, [
        'id' => REFUND,
        'object' => 'refund',
        'status' => $status,
        'payment_intent' => PI,
        'amount' => 1300,
        'currency' => 'jpy',
        'metadata' => ['app' => 'hirutasu', 'env' => 'testing', 'order_id' => (string) $orderId],
        ...$refund,
    ], $livemode);
}

/**
 * charge.refunded の本文。charge は metadata を持たない（決済画面の metadata は写らない）。返金の ID は広げていなければ無い。
 *
 * @param  array<string, mixed>  $charge  charge の項目（上書き）
 */
function chargeRefundedPayload(array $charge = []): string
{
    return eventsPayload('charge.refunded', [
        'id' => 'ch_test_events_1',
        'object' => 'charge',
        'payment_intent' => PI,
        'amount' => 1300,
        'amount_refunded' => 1300,
        'refunded' => true,
        'metadata' => [],
        'billing_details' => ['email' => 'worker@example.jp', 'name' => '現場 太郎'],
        ...$charge,
    ]);
}

/**
 * 正しい署名で Webhook に POST する。
 */
function eventsSend(string $payload): TestResponse
{
    return test()->call('POST', '/stripe/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => FakeStripeGateway::signatureFor($payload),
    ], $payload);
}

/**
 * 注文の状態の列を、cast を通さずに読む。
 *
 * @return array<string, mixed>
 */
function eventsState(int $id): array
{
    $row = DB::table('orders')->where('id', $id)
        ->first(['status', 'receipt_no', 'payment_intent_id', 'checkout_session_id', 'refund_status', 'refund_id']);
    assert($row !== null);

    return (array) $row;
}

/**
 * 注文の監査の行の [action, actor_type, metadata]（古い順）。
 *
 * @return list<array{0: string, 1: ActorType, 2: mixed}>
 */
function eventsAudits(int $id): array
{
    return array_values(AuditLog::query()->where('target_type', 'order')->where('target_id', (string) $id)->orderBy('id')->get()
        ->map(static fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->metadata])->all());
}

/**
 * Webhook の 1 回の要求で走った SQL を、業務の tx の外と中に分けて返す（RefreshDatabase の tx が 1 段ある）。
 *
 * @return array{0: list<string>, 1: list<string>}
 */
function eventsQueries(string $payload): array
{
    $base = DB::transactionLevel();
    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries, $base): void {
        $queries[] = [DB::transactionLevel() > $base, strtolower($query->sql)];
    });

    eventsSend($payload)->assertOk();

    $pick = static fn (bool $inside): array => array_values(array_map(
        static fn (array $q): string => $q[1],
        array_filter($queries, static fn (array $q): bool => $q[0] === $inside),
    ));

    return [$pick(false), $pick(true)];
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-08 01:05:00', 'UTC'));
    config(['hirutasu.alert_email' => 'alert@hirutasu.example.jp']);
    Mail::fake();
    $this->stripe = FakeStripeGateway::install();

    // ログに出た段と文と context（決済の ID や customer_details が出ないことを見る）
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log): void {
        $this->logged[] = $log->level.' '.$log->message.' '.json_encode($log->context, JSON_UNESCAPED_UNICODE);
    });
});

describe('checkout.session.expired', function (): void {
    it('PENDING の注文は EXPIRED になり、監査を 1 行書き、Stripe を呼ばない', function (): void {
        $id = eventsOrder();

        eventsSend(expiredPayload($id))->assertOk()->assertContent('');

        expect(eventsState($id))->toMatchArray(['status' => 'EXPIRED', 'receipt_no' => null, 'checkout_session_id' => SESSION])
            ->and(eventsAudits($id))->toEqual([
                ['order.expired', ActorType::Webhook, ['detail' => ['from' => 'PENDING']]],
            ]);
        $this->stripe->assertNotCalled('createRefund');
        $this->stripe->assertNotCalled('expireCheckoutSession');
        Mail::assertNothingQueued();
    });

    it('決済画面の ID をまだ持っていない PENDING（作成の tx2 の前に届いた）は、EXPIRED にするときに届いた ID も書く', function (): void {
        $id = eventsOrder(['checkout_session_id' => null]);

        eventsSend(expiredPayload($id))->assertOk();

        expect(eventsState($id))->toMatchArray(['status' => 'EXPIRED', 'checkout_session_id' => SESSION]);
    });

    it(':dataset の注文は変えず、監査も書かない（PENDING だけを EXPIRED にする）', function (array $order): void {
        $id = eventsOrder($order);
        $before = eventsState($id);

        eventsSend(expiredPayload($id))->assertOk();

        expect(eventsState($id))->toBe($before)
            ->and(eventsAudits($id))->toBe([]);
    })->with([
        'PAID' => [['status' => 'PAID', 'receipt_no' => 1, 'paid_at' => '2026-12-08 01:04:00.000000', 'payment_intent_id' => PI]],
        'CANCELED' => [['status' => 'CANCELED', 'refund_status' => 'PENDING', 'payment_intent_id' => PI]],
        'もう EXPIRED' => [['status' => 'EXPIRED']],
    ]);

    it(':dataset なら 200 で、注文を変えず、ログに ID を出さない（A-20）', function (\Closure $payload, array $order, ?string $warning): void {
        $id = eventsOrder($order);

        eventsSend($payload($id))->assertOk();

        expect(eventsState($id)['status'])->toBe('PENDING')
            ->and(eventsAudits($id))->toBe([]);

        if ($warning !== null) {
            expect($this->logged)->toContain('warning '.$warning.' []');
        }

        $log = implode("\n", $this->logged);
        expect($log)->not->toContain(SESSION)->not->toContain('cs_test_other')->not->toContain('evt_test_events_1')
            ->not->toContain((string) $id);
    })->with([
        '別の app の印' => [fn (int $id): string => expiredPayload($id, ['metadata' => ['app' => 'atlas', 'env' => 'testing', 'order_id' => (string) $id]]), [], null],
        '別の環境（env）' => [fn (int $id): string => expiredPayload($id, ['metadata' => ['app' => 'hirutasu', 'env' => 'production', 'order_id' => (string) $id]]), [], null],
        'env が無い' => [fn (int $id): string => expiredPayload($id, ['metadata' => ['app' => 'hirutasu', 'order_id' => (string) $id]]), [], null],
        'livemode が今の鍵と違う' => [fn (int $id): string => expiredPayload($id, livemode: true), [], null],
        '注文 ID が無い' => [fn (int $id): string => expiredPayload($id, ['client_reference_id' => null, 'metadata' => ['app' => 'hirutasu', 'env' => 'testing']]), [], null],
        '決済画面の ID が無い' => [fn (int $id): string => expiredPayload($id, ['id' => null]), [], null],
        '決済画面の ID が注文と違う' => [
            fn (int $id): string => expiredPayload($id),
            ['checkout_session_id' => 'cs_test_other'],
            '期限が切れた決済画面か PaymentIntent が注文と違うので、扱いませんでした。',
        ],
        'PaymentIntent が注文と違う' => [
            fn (int $id): string => expiredPayload($id, ['payment_intent' => 'pi_test_other']),
            ['payment_intent_id' => PI],
            '期限が切れた決済画面か PaymentIntent が注文と違うので、扱いませんでした。',
        ],
    ]);

    it('知らない注文 ID なら 200 で、何も書かず、アラートも出さない', function (): void {
        $id = eventsOrder();

        eventsSend(expiredPayload($id + 1000))->assertOk();

        expect(eventsState($id)['status'])->toBe('PENDING')
            ->and(DB::table('audit_logs')->count())->toBe(0);
        Mail::assertNothingQueued();
    });

    it('読みの順: お弁当の日の行を取りにいかず、tx の最初の読みは注文の行の FOR UPDATE', function (): void {
        $id = eventsOrder();

        [$outside, $inside] = eventsQueries(expiredPayload($id));

        expect(array_filter([...$outside, ...$inside], static fn (string $sql): bool => str_contains($sql, '`service_days`')))->toBe([])
            ->and($inside[0])->toStartWith('select * from `orders`')->toEndWith('for update')
            ->and($inside[1])->toStartWith('update `orders`')
            ->and(eventsState($id)['status'])->toBe('EXPIRED');
    });
});

describe('返金のイベントで refund_status を決める', function (): void {
    it(':dataset で refund_status を決め、返金の ID を書き、監査を 1 行書く（返金の ID を知らなくても PaymentIntent で引く）', function (\Closure $payload, string $type, string $status): void {
        $id = eventsCanceledOrder();

        eventsSend($payload($id))->assertOk()->assertContent('');

        expect(eventsState($id))->toMatchArray([
            'status' => 'CANCELED',
            'payment_intent_id' => PI,
            'refund_status' => $status,
            'refund_id' => $type === 'charge.refunded' ? null : REFUND,
        ])->and(eventsAudits($id))->toEqual([
            ['order.refund_updated', ActorType::Webhook, ['detail' => ['event' => $type, 'from' => 'PENDING', 'refundStatus' => $status]]],
        ]);
        $this->stripe->assertNotCalled('createRefund');
    })->with([
        'refund.created（succeeded）' => [fn (int $id): string => refundPayload($id, 'refund.created', 'succeeded'), 'refund.created', 'SUCCEEDED'],
        'refund.updated（succeeded）' => [fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded'), 'refund.updated', 'SUCCEEDED'],
        'refund.failed（failed）' => [fn (int $id): string => refundPayload($id, 'refund.failed', 'failed'), 'refund.failed', 'FAILED'],
        'refund.updated（canceled）' => [fn (int $id): string => refundPayload($id, 'refund.updated', 'canceled'), 'refund.updated', 'FAILED'],
        'charge.refunded（metadata なし・返金の ID なし）' => [fn (int $id): string => chargeRefundedPayload(), 'charge.refunded', 'SUCCEEDED'],
    ]);

    it(':dataset の返金（まだ決まっていない）は PENDING のまま返金の ID だけを書く', function (string $status): void {
        $id = eventsCanceledOrder();

        eventsSend(refundPayload($id, 'refund.created', $status))->assertOk();

        expect(eventsState($id))->toMatchArray(['refund_status' => 'PENDING', 'refund_id' => REFUND])
            ->and(eventsAudits($id))->toEqual([
                ['order.refund_updated', ActorType::Webhook, ['detail' => ['event' => 'refund.created', 'from' => 'PENDING', 'refundStatus' => 'PENDING']]],
            ]);
        Mail::assertNothingQueued();
    })->with(['pending', 'requires_action']);

    it('返金の ID を知っている注文は、返金の ID で引く（PaymentIntent の無い通知でも）', function (): void {
        $id = eventsCanceledOrder(['refund_id' => REFUND]);

        eventsSend(refundPayload($id, 'refund.updated', 'succeeded', ['payment_intent' => null]))->assertOk();

        expect(eventsState($id))->toMatchArray(['refund_status' => 'SUCCEEDED', 'refund_id' => REFUND, 'payment_intent_id' => PI]);
    });

    it('返金の状態がまだ無い（NULL）取消済みの注文も決める', function (): void {
        $id = eventsCanceledOrder(['refund_status' => null]);

        eventsSend(refundPayload($id, 'refund.updated', 'succeeded'))->assertOk();

        expect(eventsState($id)['refund_status'])->toBe('SUCCEEDED')
            ->and(eventsAudits($id)[0][2])->toEqual(['detail' => ['event' => 'refund.updated', 'from' => null, 'refundStatus' => 'SUCCEEDED']]);
    });

    it('FAILED にしたら、注文 ID だけのアラートを 1 回出す（再送では出さない）', function (): void {
        $id = eventsCanceledOrder();
        $payload = refundPayload($id, 'refund.failed', 'failed');

        eventsSend($payload)->assertOk();
        eventsSend($payload)->assertOk();

        expect(eventsState($id)['refund_status'])->toBe('FAILED')
            ->and(eventsAudits($id))->toHaveCount(1);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('alert@hirutasu.example.jp')
            && str_contains($mail->alertSubject, "注文 {$id}")
            && ! str_contains($mail->alertSubject.$mail->alertBody, PI)
            && ! str_contains($mail->alertSubject.$mail->alertBody, REFUND));
    });

    it('同じ通知の再送は、何も書かない（監査は 1 行のまま）', function (): void {
        $id = eventsCanceledOrder();
        $payload = refundPayload($id, 'refund.updated', 'succeeded');

        eventsSend($payload)->assertOk();
        $this->travel(5)->minutes();
        eventsSend($payload)->assertOk();
        eventsSend(chargeRefundedPayload())->assertOk();

        expect(eventsState($id))->toMatchArray(['refund_status' => 'SUCCEEDED', 'refund_id' => REFUND])
            ->and(eventsAudits($id))->toHaveCount(1);
    });

    it('終わりの状態は動かさない（:dataset）', function (string $status, \Closure $payload): void {
        $id = eventsCanceledOrder(['refund_status' => $status, 'refund_id' => REFUND]);

        eventsSend($payload($id))->assertOk();

        expect(eventsState($id))->toMatchArray(['refund_status' => $status, 'refund_id' => REFUND])
            ->and(eventsAudits($id))->toBe([]);
        Mail::assertNothingQueued();
    })->with([
        'SUCCEEDED ← refund.created（pending）' => ['SUCCEEDED', fn (int $id): string => refundPayload($id, 'refund.created', 'pending')],
        'FAILED ← refund.created（pending）' => ['FAILED', fn (int $id): string => refundPayload($id, 'refund.created', 'pending')],
        'FAILED ← charge.refunded' => ['FAILED', fn (int $id): string => chargeRefundedPayload()],
    ]);

    it('SUCCEEDED の注文に :dataset が届いたら、状態は戻さず、warning と注文 ID だけのアラートを出す', function (string $type, string $status): void {
        $id = eventsCanceledOrder(['refund_status' => 'SUCCEEDED', 'refund_id' => REFUND]);

        eventsSend(refundPayload($id, $type, $status))->assertOk();

        expect(eventsState($id))->toMatchArray(['refund_status' => 'SUCCEEDED', 'refund_id' => REFUND])
            ->and(eventsAudits($id))->toBe([])
            ->and($this->logged)->toContain('warning 返金済みの注文に返金の失敗が届いたので、状態を変えずにアラートを出します。 {"type":"'.$type.'"}');
        Mail::assertQueuedCount(1);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('alert@hirutasu.example.jp')
            && str_contains($mail->alertSubject, "注文 {$id}")
            && str_contains($mail->alertSubject, '返金済みの注文に返金の失敗')
            && ! str_contains($mail->alertSubject.$mail->alertBody, PI)
            && ! str_contains($mail->alertSubject.$mail->alertBody, REFUND));
    })->with([
        'refund.failed（failed）' => ['refund.failed', 'failed'],
        'refund.updated（canceled）' => ['refund.updated', 'canceled'],
    ]);

    it('pending の返金 → charge.refunded → refund.failed の順でも、失敗を黙って捨てずアラートを出す', function (): void {
        $id = eventsCanceledOrder();

        eventsSend(refundPayload($id, 'refund.created', 'pending'))->assertOk();
        eventsSend(chargeRefundedPayload())->assertOk();
        Mail::assertNothingQueued();

        eventsSend(refundPayload($id, 'refund.failed', 'failed'))->assertOk();

        expect(eventsState($id))->toMatchArray(['refund_status' => 'SUCCEEDED', 'refund_id' => REFUND]);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => str_contains($mail->alertSubject, "注文 {$id}")
            && str_contains($mail->alertSubject, '返金済みの注文に返金の失敗'));
    });

    it('SUCCEEDED の注文に、別の返金の ID の失敗が届いても、アラートを出さない（ID の一致を先に見る）', function (): void {
        $id = eventsCanceledOrder(['refund_status' => 'SUCCEEDED', 'refund_id' => REFUND]);

        eventsSend(refundPayload($id, 'refund.failed', 'failed', ['id' => 're_test_events_other']))->assertOk();

        expect(eventsState($id))->toMatchArray(['refund_status' => 'SUCCEEDED', 'refund_id' => REFUND]);
        Mail::assertNothingQueued();
    });

    it('部分返金（:dataset）は状態を変えない', function (\Closure $payload, string $type): void {
        $id = eventsCanceledOrder();

        eventsSend($payload($id))->assertOk();

        expect(eventsState($id))->toMatchArray(['refund_status' => 'PENDING', 'refund_id' => null])
            ->and(eventsAudits($id))->toBe([])
            ->and($this->logged)->toContain('warning 部分返金（または額の無い返金）の通知なので、返金の状態を変えませんでした。 {"type":"'.$type.'"}');
    })->with([
        'refund.updated の額が足りない' => [fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded', ['amount' => 500]), 'refund.updated'],
        'refund.updated の額が無い' => [fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded', ['amount' => null]), 'refund.updated'],
        'charge.refunded の累計が足りない' => [fn (int $id): string => chargeRefundedPayload(['amount_refunded' => 500]), 'charge.refunded'],
    ]);

    it(':dataset の注文に届いた返金は、状態を変えず warning を残す（返金するのは取り消した注文だけ）', function (array $order): void {
        $id = eventsOrder(['payment_intent_id' => PI, ...$order]);
        $before = eventsState($id);

        eventsSend(refundPayload($id, 'refund.updated', 'succeeded'))->assertOk();

        expect(eventsState($id))->toBe($before)
            ->and(eventsAudits($id))->toBe([])
            ->and($this->logged)->toContain('warning 取り消していない注文に返金の通知が届いたので、状態を変えませんでした。 {"type":"refund.updated"}');
    })->with([
        'PAID' => [['status' => 'PAID', 'receipt_no' => 1, 'paid_at' => '2026-12-08 01:04:00.000000']],
        'PENDING' => [[]],
    ]);

    it(':dataset なら 200 で、注文を変えず、ログに ID を出さない（A-20）', function (\Closure $payload, array $order, ?string $warning): void {
        $id = eventsCanceledOrder($order);
        $before = eventsState($id);

        eventsSend($payload($id))->assertOk();

        expect(eventsState($id))->toBe($before)
            ->and(eventsAudits($id))->toBe([]);
        Mail::assertNothingQueued();

        if ($warning !== null) {
            expect($this->logged)->toContain('warning '.$warning.' []');
        }

        $log = implode("\n", $this->logged);
        expect($log)->not->toContain(PI)->not->toContain(REFUND)->not->toContain('re_test_other')->not->toContain('evt_test_events_1')
            ->not->toContain('worker@example.jp')->not->toContain((string) $id);
    })->with([
        '別の app の印' => [fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded', ['metadata' => ['app' => 'atlas', 'env' => 'testing', 'order_id' => (string) $id]]), [], null],
        'metadata が無い（ダッシュボードの手の返金）' => [fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded', ['metadata' => []]), [], null],
        '別の環境（env）' => [fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded', ['metadata' => ['app' => 'hirutasu', 'env' => 'production', 'order_id' => (string) $id]]), [], null],
        'env が無い' => [fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded', ['metadata' => ['app' => 'hirutasu', 'order_id' => (string) $id]]), [], null],
        'livemode が今の鍵と違う（refund.*）' => [fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded', livemode: true), [], null],
        'livemode が今の鍵と違う（charge.refunded）' => [fn (int $id): string => str_replace('"livemode":false', '"livemode":true', chargeRefundedPayload()), [], null],
        '返金の ID も PaymentIntent も無い' => [fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded', ['id' => null, 'payment_intent' => null]), [], null],
        '知らない返金の ID と PaymentIntent' => [fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded', ['id' => 're_test_other', 'payment_intent' => 'pi_test_other']), [], null],
        '返金の ID が注文と違う' => [
            fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded', ['id' => 're_test_other']),
            ['refund_id' => REFUND],
            '届いた返金の注文 ID・返金の ID・PaymentIntent が注文と違うので、扱いませんでした。',
        ],
        'PaymentIntent が注文と違う（返金の ID で引いた）' => [
            fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded', ['payment_intent' => 'pi_test_other']),
            ['refund_id' => REFUND],
            '届いた返金の注文 ID・返金の ID・PaymentIntent が注文と違うので、扱いませんでした。',
        ],
        'metadata の注文 ID が注文と違う' => [
            fn (int $id): string => refundPayload($id, 'refund.updated', 'succeeded', ['metadata' => ['app' => 'hirutasu', 'env' => 'testing', 'order_id' => (string) ($id + 1000)]]),
            [],
            '届いた返金の注文 ID・返金の ID・PaymentIntent が注文と違うので、扱いませんでした。',
        ],
    ]);

    it('今の鍵が live なら、livemode=true の返金の通知を扱う', function (): void {
        $this->stripe = FakeStripeGateway::install(live: true);
        $id = eventsCanceledOrder(['livemode' => true]);

        eventsSend(refundPayload($id, 'refund.updated', 'succeeded'))->assertOk();
        expect(eventsState($id)['refund_status'])->toBe('PENDING');

        eventsSend(refundPayload($id, 'refund.updated', 'succeeded', livemode: true))->assertOk();
        expect(eventsState($id)['refund_status'])->toBe('SUCCEEDED');
    });

    it('「返金済み」の返事では決めず、後から届いた返金のイベントで SUCCEEDED に決める', function (): void {
        // 締めた日に支払いが届く → 取り消して返金を頼む → Stripe の返事は「返金済み」
        $id = eventsOrder(['checkout_session_id' => SESSION]);
        DB::table('service_days')->where('id', DB::table('orders')->where('id', $id)->value('service_day_id'))->update(['status' => 'CLOSED']);
        $this->stripe->willThrow('createRefund', new AlreadyRefunded('もう返金済みです。', 400, 'charge_already_refunded'));

        eventsSend(eventsPayload('checkout.session.completed', [
            'id' => SESSION,
            'object' => 'checkout.session',
            'status' => 'complete',
            'payment_status' => 'paid',
            'payment_intent' => PI,
            'amount_total' => 1300,
            'currency' => 'jpy',
            'client_reference_id' => (string) $id,
            'metadata' => ['app' => 'hirutasu', 'env' => 'testing', 'order_id' => (string) $id],
        ]))->assertOk();

        $this->stripe->assertCalled('createRefund');
        expect(eventsState($id))->toMatchArray(['status' => 'CANCELED', 'refund_status' => 'PENDING', 'refund_id' => null]);

        // 返金の ID は注文の行にまだ無いが、PaymentIntent で引いて決める
        eventsSend(refundPayload($id, 'refund.updated', 'succeeded'))->assertOk();

        expect(eventsState($id))->toMatchArray(['status' => 'CANCELED', 'refund_status' => 'SUCCEEDED', 'refund_id' => REFUND]);
        $this->stripe->assertCalled('createRefund');
    });

    it('charge.refunded の billing_details（メール・名前）を注文・監査・ログに写さない', function (): void {
        $id = eventsCanceledOrder();

        eventsSend(chargeRefundedPayload())->assertOk();

        $order = json_encode(DB::table('orders')->where('id', $id)->first(), JSON_UNESCAPED_UNICODE);
        $audits = json_encode(DB::table('audit_logs')->get(), JSON_UNESCAPED_UNICODE);
        $log = implode("\n", $this->logged);

        expect(eventsState($id)['refund_status'])->toBe('SUCCEEDED')
            ->and($order.$audits.$log)->not->toContain('worker@example.jp')->not->toContain('現場 太郎');
    });

    it('読みの順: 注文を引くのは tx の外で、お弁当の日の行を取りにいかず、tx の最初の読みは注文の行の FOR UPDATE', function (): void {
        $id = eventsCanceledOrder();

        [$outside, $inside] = eventsQueries(refundPayload($id, 'refund.updated', 'succeeded'));

        expect(array_filter([...$outside, ...$inside], static fn (string $sql): bool => str_contains($sql, '`service_days`')))->toBe([])
            // 返金の ID で引き（知らない）、PaymentIntent で引く
            ->and(array_values(array_filter($outside, static fn (string $sql): bool => str_contains($sql, 'from `orders`'))))->toHaveCount(2)
            ->and($inside[0])->toStartWith('select * from `orders`')->toEndWith('for update')
            ->and($inside[1])->toStartWith('update `orders`')
            ->and(eventsState($id)['refund_status'])->toBe('SUCCEEDED');
    });
});
