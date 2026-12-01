<?php

declare(strict_types=1);

// 助けの関数を、このファイルだけの名前空間に置く（Pest は全部の試験のファイルを 1 つのプロセスで読む）。

namespace Tests\Feature\Webhook\StripeRefundDecisionsTest;

use App\Domain\Audit\ActorType;
use App\Mail\AlertMail;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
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
| 返金のイベントの、波 5 の後に決めた事（設計書 §5-3・§12-1・M3 の計画 A-20）。HTTP で POST /stripe/webhook を送る。
| - charge.refunded は refund_status を決めない。PAID か PENDING の注文が全額返金されたら、状態は変えずアラートを出す
|   （ダッシュボードの手の返金）。charge は metadata を持たないので、payment_intent_id で注文を引く（A-20 の例外）。
| - FAILED の注文に新しい返金の ID の succeeded が届いたら、SUCCEEDED にする（運営者が手で返し直した・O-20）。
|   ダッシュボードの返金は metadata を持たないので、印（app と env）の無い refund.* は、終わりの状態の注文にだけ当てる（A-20 の例外）。
| - ダッシュボードで返金した後に取り消すと、RefundRequester が「返金済み」の返事で SUCCEEDED にする。
| Stripe は FakeStripeGateway にする（署名の検証は本物と同じ物）。注文の行は DB に直に足す。今の時刻は 2026-12-08 01:05（UTC）。
*/

const PI = 'pi_test_decisions_1';

const REFUND = 're_test_decisions_1';

const RETRY_REFUND = 're_test_decisions_retry';

const DASHBOARD_REFUND = 're_test_decisions_dashboard';

/**
 * 注文の行を DB に直に足す（店・現場・QR・売り手・お弁当の日も作る）。既定は支払いが済んだ PAID の注文（1,300 円）。id を返す。
 *
 * @param  array<string, mixed>  $overrides  注文の列
 */
function decisionsOrder(array $overrides = []): int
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
        'status' => 'PAID',
        'receipt_no' => 1,
        'paid_at' => '2026-12-08 01:04:00.000000',
        'hold_expires_at' => '2026-12-08 01:10:00.000000',
        'checkout_session_id' => 'cs_test_decisions_1',
        'livemode' => false,
        'payment_intent_id' => PI,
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
 * 返金が失敗した取消済みの注文（CANCELED・refund_status=FAILED・最初の返金の ID あり）。
 *
 * @param  array<string, mixed>  $overrides  注文の列
 */
function decisionsFailedOrder(array $overrides = []): int
{
    return decisionsOrder([
        'status' => 'CANCELED',
        'receipt_no' => null,
        'refund_status' => 'FAILED',
        'refund_id' => REFUND,
        ...$overrides,
    ]);
}

/**
 * Stripe が送る形のイベントの本文。
 *
 * @param  array<string, mixed>  $object  data.object
 */
function decisionsPayload(string $type, array $object, bool $livemode = false): string
{
    return (string) json_encode([
        'id' => 'evt_test_decisions_1',
        'object' => 'event',
        'type' => $type,
        'livemode' => $livemode,
        'data' => ['object' => $object],
    ]);
}

/**
 * charge.refunded の本文。既定は全額（1,300 円）の返金。charge は metadata を持たない。
 *
 * @param  array<string, mixed>  $charge  charge の項目（上書き）
 */
function chargePayload(array $charge = [], bool $livemode = false): string
{
    return decisionsPayload('charge.refunded', [
        'id' => 'ch_test_decisions_1',
        'object' => 'charge',
        'payment_intent' => PI,
        'amount' => 1300,
        'amount_refunded' => 1300,
        'refunded' => true,
        'metadata' => [],
        'billing_details' => ['email' => 'worker@example.jp', 'name' => '現場 太郎'],
        ...$charge,
    ], $livemode);
}

/**
 * refund.* の本文。既定は返し直した返金（新しい返金の ID）の、全額の succeeded。metadata は app・env・order_id を持つ。
 *
 * @param  array<string, mixed>  $refund  返金の項目（上書き）
 */
function retryPayload(int $orderId, string $type = 'refund.updated', string $status = 'succeeded', array $refund = []): string
{
    return decisionsPayload($type, [
        'id' => RETRY_REFUND,
        'object' => 'refund',
        'status' => $status,
        'payment_intent' => PI,
        'amount' => 1300,
        'currency' => 'jpy',
        'metadata' => ['app' => 'hirutasu', 'env' => 'testing', 'order_id' => (string) $orderId],
        ...$refund,
    ]);
}

/**
 * ダッシュボードで手で返した返金の refund.*。昼タスの印（metadata）を持たない。既定は全額の succeeded。
 *
 * @param  array<string, mixed>  $refund  返金の項目（上書き）
 */
function dashboardPayload(string $type = 'refund.created', string $status = 'succeeded', array $refund = []): string
{
    return decisionsPayload($type, [
        'id' => DASHBOARD_REFUND,
        'object' => 'refund',
        'status' => $status,
        'payment_intent' => PI,
        'amount' => 1300,
        'currency' => 'jpy',
        'metadata' => [],
        ...$refund,
    ]);
}

/**
 * 正しい署名で Webhook に POST する。
 */
function decisionsSend(string $payload): TestResponse
{
    return test()->call('POST', '/stripe/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => FakeStripeGateway::signatureFor($payload),
    ], $payload);
}

/**
 * 注文の行を、cast を通さずに読む（updated_at も見る＝書いていないことを見る）。
 *
 * @return array<string, mixed>
 */
function decisionsState(int $id): array
{
    $row = DB::table('orders')->where('id', $id)
        ->first(['status', 'receipt_no', 'payment_intent_id', 'refund_status', 'refund_id', 'updated_at']);
    assert($row !== null);

    return (array) $row;
}

/**
 * 注文の監査の行の [action, actor_type, metadata]（古い順）。
 *
 * @return list<array{0: string, 1: ActorType, 2: mixed}>
 */
function decisionsAudits(int $id): array
{
    return array_values(AuditLog::query()->where('target_type', 'order')->where('target_id', (string) $id)->orderBy('id')->get()
        ->map(static fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->metadata])->all());
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-08 01:05:00', 'UTC'));
    config(['hirutasu.alert_email' => 'alert@hirutasu.example.jp']);
    Mail::fake();
    $this->stripe = FakeStripeGateway::install();

    // ログに出た段と文と context（決済の ID や billing_details が出ないことを見る）
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log): void {
        $this->logged[] = $log->level.' '.$log->message.' '.json_encode($log->context, JSON_UNESCAPED_UNICODE);
    });
});

describe('charge.refunded（状態を決めない・頼んでいない返金のアラート）', function (): void {
    it('PAID の注文が全額返金されたら、状態を変えず、注文 ID と額だけのアラートを 1 回出す', function (): void {
        $id = decisionsOrder();
        $before = decisionsState($id);

        decisionsSend(chargePayload())->assertOk()->assertContent('');

        expect(decisionsState($id))->toBe($before)
            ->and(decisionsAudits($id))->toBe([])
            ->and($this->logged)->toContain('warning 取り消していない注文が全額返金されたので、状態を変えずにアラートを出します。 {"type":"charge.refunded"}');
        Mail::assertQueuedCount(1);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('alert@hirutasu.example.jp')
            && str_contains($mail->alertSubject, "注文 {$id}")
            && str_contains($mail->alertSubject, '頼んでいない返金')
            && str_contains($mail->alertBody, '1,300 円')
            && str_contains($mail->alertBody, '昼タスでもこの注文を取り消してください')
            && ! str_contains($mail->alertSubject.$mail->alertBody, PI)
            && ! str_contains($mail->alertSubject.$mail->alertBody, 'ch_test_decisions_1')
            && ! str_contains($mail->alertSubject.$mail->alertBody, 'worker@example.jp')
            && ! str_contains($mail->alertSubject.$mail->alertBody, '現場 太郎'));
        $this->stripe->assertNotCalled('createRefund');
    });

    it('PENDING の注文は payment_intent_id を持たないので引けず、アラートを出さない（今の範囲・額が合わなかった支払いのダッシュボードの返金は拾えない）', function (): void {
        // 本番の PENDING の行の形: payment_intent_id を書くのは PAID にするときと取消だけ（額が合わない支払いも書かずに返る）
        $id = decisionsOrder(['status' => 'PENDING', 'receipt_no' => null, 'paid_at' => null, 'payment_intent_id' => null]);
        $before = decisionsState($id);

        decisionsSend(chargePayload())->assertOk();

        expect(decisionsState($id))->toBe($before)
            ->and($this->logged)->toContain('info Stripe の通知を扱わずに受けました。 {"type":"charge.refunded","reason":"注文が見つからない"}');
        Mail::assertNothingQueued();
    });

    it('累計が注文の額を越えていても全額として扱う', function (): void {
        $id = decisionsOrder();

        decisionsSend(chargePayload(['amount_refunded' => 1500]))->assertOk();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => str_contains($mail->alertBody, '1,500 円'));
    });

    it('PAID の注文の :dataset は、状態を変えず、アラートを出さず warning だけ残す', function (array $charge): void {
        $id = decisionsOrder();
        $before = decisionsState($id);

        decisionsSend(chargePayload($charge))->assertOk();

        expect(decisionsState($id))->toBe($before)
            ->and($this->logged)->toContain('warning 取り消していない注文に一部の返金（または額の無い返金）が届いたので、何もしませんでした。 {"type":"charge.refunded"}');
        Mail::assertNothingQueued();
    })->with([
        '一部の返金' => [['amount_refunded' => 1299]],
        '額が無い' => [['amount_refunded' => null]],
    ]);

    it(':dataset の注文には、状態もアラートも出さない（取り消した注文の返金は refund のイベントで決める）', function (array $order, array $charge = []): void {
        $id = decisionsOrder($order);
        $before = decisionsState($id);

        decisionsSend(chargePayload($charge))->assertOk();

        expect(decisionsState($id))->toBe($before)
            ->and(decisionsAudits($id))->toBe([]);
        Mail::assertNothingQueued();
    })->with([
        'CANCELED（返金は PENDING・返金の ID なし）' => [['status' => 'CANCELED', 'receipt_no' => null, 'refund_status' => 'PENDING']],
        'CANCELED（返金の状態が NULL）' => [['status' => 'CANCELED', 'receipt_no' => null]],
        'CANCELED（返金は FAILED）' => [['status' => 'CANCELED', 'receipt_no' => null, 'refund_status' => 'FAILED', 'refund_id' => REFUND]],
        'CANCELED（返金は PENDING・返金の ID あり・charge に返金の ID）' => [
            ['status' => 'CANCELED', 'receipt_no' => null, 'refund_status' => 'PENDING', 'refund_id' => REFUND],
            ['refunds' => ['object' => 'list', 'data' => [['id' => REFUND, 'object' => 'refund']]]],
        ],
        'EXPIRED' => [['status' => 'EXPIRED', 'receipt_no' => null, 'paid_at' => null]],
    ]);

    it(':dataset なら 200 で、何も書かず、アラートを出さず、ログに ID を出さない', function (\Closure $payload): void {
        $id = decisionsOrder();
        $before = decisionsState($id);

        decisionsSend($payload())->assertOk();

        expect(decisionsState($id))->toBe($before);
        Mail::assertNothingQueued();

        $log = implode("\n", $this->logged);
        expect($log)->not->toContain(PI)->not->toContain('pi_test_other')->not->toContain('evt_test_decisions_1')
            ->not->toContain('worker@example.jp')->not->toContain((string) $id);
    })->with([
        'livemode が今の鍵と違う' => [fn (): string => chargePayload(livemode: true)],
        'PaymentIntent が無い' => [fn (): string => chargePayload(['payment_intent' => null])],
        '知らない PaymentIntent' => [fn (): string => chargePayload(['payment_intent' => 'pi_test_other'])],
    ]);

    it('payment_intent_id で引くだけで、tx もロックも持たず、何も書かない（お弁当の日の行も取りにいかない）', function (): void {
        $id = decisionsOrder();
        $base = DB::transactionLevel();
        $queries = [];

        DB::listen(function (QueryExecuted $query) use (&$queries, $base): void {
            if (str_contains($query->sql, '`orders`') || str_contains($query->sql, '`service_days`')) {
                $queries[] = [DB::transactionLevel() > $base, strtolower($query->sql), $query->bindings];
            }
        });

        decisionsSend(chargePayload())->assertOk();

        expect($queries)->toHaveCount(1)
            ->and($queries[0][0])->toBeFalse()
            ->and($queries[0][1])->toStartWith('select')->toContain('`payment_intent_id` = ?')->not->toContain('for update')
            ->and($queries[0][2])->toContain(PI);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => str_contains($mail->alertSubject, "注文 {$id}"));
    });

    it('billing_details（メール・名前）を注文・監査・ログ・アラートに写さない', function (): void {
        $id = decisionsOrder();

        decisionsSend(chargePayload())->assertOk();

        $order = json_encode(DB::table('orders')->where('id', $id)->first(), JSON_UNESCAPED_UNICODE);
        $audits = json_encode(DB::table('audit_logs')->get(), JSON_UNESCAPED_UNICODE);
        $log = implode("\n", $this->logged);

        expect($order.$audits.$log)->not->toContain('worker@example.jp')->not->toContain('現場 太郎');
    });
});

describe('FAILED の注文の返し直し（O-20）', function (): void {
    it(':dataset で新しい返金の ID の succeeded が届いたら、FAILED から SUCCEEDED にし、返金の ID を新しい物にし、監査を 1 行書く', function (string $type): void {
        $id = decisionsFailedOrder();

        decisionsSend(retryPayload($id, $type))->assertOk()->assertContent('');

        expect(decisionsState($id))->toMatchArray(['status' => 'CANCELED', 'refund_status' => 'SUCCEEDED', 'refund_id' => RETRY_REFUND, 'payment_intent_id' => PI])
            ->and(decisionsAudits($id))->toEqual([
                ['order.refund_updated', ActorType::Webhook, ['detail' => ['event' => $type, 'from' => 'FAILED', 'refundStatus' => 'SUCCEEDED']]],
            ]);
        Mail::assertNothingQueued();
        $this->stripe->assertNotCalled('createRefund');
    })->with(['refund.created', 'refund.updated']);

    it('返し直した後は、再送でも古い返金の失敗でも SUCCEEDED から戻さない（監査は 1 行のまま・アラートも出さない）', function (): void {
        $id = decisionsFailedOrder();

        decisionsSend(retryPayload($id))->assertOk();
        decisionsSend(retryPayload($id))->assertOk();
        decisionsSend(retryPayload($id, 'refund.failed', 'failed', ['id' => REFUND]))->assertOk();
        decisionsSend(retryPayload($id, 'refund.updated', 'pending'))->assertOk();

        expect(decisionsState($id))->toMatchArray(['refund_status' => 'SUCCEEDED', 'refund_id' => RETRY_REFUND])
            ->and(decisionsAudits($id))->toHaveCount(1);
        Mail::assertNothingQueued();
    });

    it('FAILED の注文に :dataset が届いても、状態も返金の ID も変えない', function (\Closure $payload): void {
        $id = decisionsFailedOrder();
        $before = decisionsState($id);

        decisionsSend($payload($id))->assertOk();

        expect(decisionsState($id))->toBe($before)
            ->and(decisionsAudits($id))->toBe([]);
        Mail::assertNothingQueued();
    })->with([
        '同じ返金の ID の succeeded' => [fn (int $id): string => retryPayload($id, refund: ['id' => REFUND])],
        '新しい返金の ID の pending' => [fn (int $id): string => retryPayload($id, 'refund.created', 'pending')],
        '新しい返金の ID の failed' => [fn (int $id): string => retryPayload($id, 'refund.failed', 'failed')],
        '新しい返金の ID の一部の返金' => [fn (int $id): string => retryPayload($id, refund: ['amount' => 500])],
        '新しい返金の ID だが PaymentIntent が違う' => [fn (int $id): string => retryPayload($id, refund: ['payment_intent' => 'pi_test_other'])],
        '新しい返金の ID だが metadata の注文 ID が違う' => [fn (int $id): string => retryPayload($id, refund: ['metadata' => ['app' => 'hirutasu', 'env' => 'testing', 'order_id' => (string) ($id + 1000)]])],
        'metadata の app が別の値' => [fn (int $id): string => retryPayload($id, refund: ['metadata' => ['app' => 'other', 'env' => 'testing', 'order_id' => (string) $id]])],
        'metadata の env が別の値' => [fn (int $id): string => retryPayload($id, refund: ['metadata' => ['app' => 'hirutasu', 'env' => 'production', 'order_id' => (string) $id]])],
        'metadata に app だけある（env が無い）' => [fn (int $id): string => retryPayload($id, refund: ['metadata' => ['app' => 'hirutasu']])],
        '印の無い返金の pending' => [fn (int $id): string => dashboardPayload('refund.created', 'pending')],
        '印の無い返金の一部の返金' => [fn (int $id): string => dashboardPayload(refund: ['amount' => 500])],
        '印の無い返金だが PaymentIntent が違う' => [fn (int $id): string => dashboardPayload(refund: ['payment_intent' => 'pi_test_other'])],
        '印の無い返金だが livemode が違う' => [fn (int $id): string => str_replace('"livemode":false', '"livemode":true', dashboardPayload())],
    ]);

    it('ダッシュボードで返し直した（印の無い）返金の :dataset の succeeded で、FAILED から SUCCEEDED にし、返金の ID を新しい物にする', function (string $type): void {
        $id = decisionsFailedOrder();

        decisionsSend(dashboardPayload($type))->assertOk()->assertContent('');

        expect(decisionsState($id))->toMatchArray(['status' => 'CANCELED', 'refund_status' => 'SUCCEEDED', 'refund_id' => DASHBOARD_REFUND])
            ->and(decisionsAudits($id))->toEqual([
                ['order.refund_updated', ActorType::Webhook, ['detail' => ['event' => $type, 'from' => 'FAILED', 'refundStatus' => 'SUCCEEDED']]],
            ]);
        Mail::assertNothingQueued();

        // その返金が後から失敗になれば、状態は戻さずアラートを出す
        decisionsSend(dashboardPayload('refund.failed', 'failed'))->assertOk();

        expect(decisionsState($id))->toMatchArray(['refund_status' => 'SUCCEEDED', 'refund_id' => DASHBOARD_REFUND]);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => str_contains($mail->alertSubject, "返金済みの注文に返金の失敗が届きました（注文 {$id}）"));
    })->with(['refund.created', 'refund.updated']);

    it('印の無い返金は、返金の状態が決まっていない :dataset の注文には使わない（状態・監査・アラートなし）', function (array $order): void {
        $id = decisionsOrder($order);
        $before = decisionsState($id);

        decisionsSend(dashboardPayload())->assertOk();
        decisionsSend(dashboardPayload('refund.failed', 'failed'))->assertOk();

        expect(decisionsState($id))->toBe($before)
            ->and(decisionsAudits($id))->toBe([])
            ->and($this->logged)->toContain('info 昼タスの印が無い返金の通知は、返金の状態が決まっていない注文には使いません。 {"type":"refund.created"}');
        Mail::assertNothingQueued();
    })->with([
        'PAID' => [[]],
        'CANCELED（返金は PENDING・返金の ID なし）' => [['status' => 'CANCELED', 'receipt_no' => null, 'refund_status' => 'PENDING']],
        'CANCELED（返金の状態が NULL）' => [['status' => 'CANCELED', 'receipt_no' => null]],
    ]);

    it('SUCCEEDED の注文に、新しい返金の ID の succeeded が届いても、返金の ID を書き換えない', function (): void {
        $id = decisionsFailedOrder(['refund_status' => 'SUCCEEDED']);
        $before = decisionsState($id);

        decisionsSend(retryPayload($id))->assertOk();

        expect(decisionsState($id))->toBe($before)
            ->and(decisionsAudits($id))->toBe([]);
        Mail::assertNothingQueued();
    });
});

describe('ダッシュボードで返金した注文を、後から昼タスで取り消す', function (): void {
    it('アラートの後に作業員が取り消すと、「返金済み」の返事で SUCCEEDED にし、片付けはもう頼み直さない', function (): void {
        $token = Tokens::generate();
        $id = decisionsOrder(['access_token_hash' => app(Tokens::class)->hash($token)]);
        $this->stripe->willThrow('createRefund', new AlreadyRefunded('もう返金済みです。', 400, 'charge_already_refunded'));

        // ダッシュボードの全額返金（本物と同じく印の無い refund.created と charge.refunded）→ 状態は PAID のまま、アラートが 1 回
        decisionsSend(dashboardPayload())->assertOk();
        decisionsSend(chargePayload())->assertOk();

        expect(decisionsState($id))->toMatchArray(['status' => 'PAID', 'refund_status' => null, 'refund_id' => null]);
        Mail::assertQueuedCount(1);

        // 手順書どおり昼タスでも取り消す → 返金の依頼（ジョブは sync）は「返金済み」の返事 → SUCCEEDED（返金の ID は無いまま）
        test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.30'])->post('/g/order/'.$token.'/cancel')->assertRedirect();

        $this->stripe->assertCalled('createRefund');
        expect(decisionsState($id))->toMatchArray(['status' => 'CANCELED', 'refund_status' => 'SUCCEEDED', 'refund_id' => null])
            ->and(array_column(decisionsAudits($id), 0))->toBe(['order.canceled', 'order.refund_requested'])
            ->and(decisionsAudits($id)[1][2])->toBe(['detail' => ['refundStatus' => 'SUCCEEDED', 'alreadyRefunded' => true]]);

        // 片付けの拾い直し（5 分より後）でも、もう頼まない
        $this->travel(10)->minutes();
        $this->artisan('hirutasu:order-sweep')->assertSuccessful();

        $this->stripe->assertCalled('createRefund', 1);

        // charge.refunded の再送では何も書かず、アラートも重ねない
        decisionsSend(chargePayload())->assertOk();

        expect(decisionsState($id))->toMatchArray(['refund_status' => 'SUCCEEDED', 'refund_id' => null]);
        Mail::assertQueuedCount(1);

        // ダッシュボードの返金が後から失敗になれば、状態は戻さずアラートを出す
        decisionsSend(dashboardPayload('refund.failed', 'failed'))->assertOk();

        expect(decisionsState($id))->toMatchArray(['status' => 'CANCELED', 'refund_status' => 'SUCCEEDED']);
        Mail::assertQueuedCount(2);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => str_contains($mail->alertSubject, "返金済みの注文に返金の失敗が届きました（注文 {$id}）"));
    });
});
