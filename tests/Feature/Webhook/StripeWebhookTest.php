<?php

declare(strict_types=1);

// 助けの関数を、このファイルだけの名前空間に置く（Pest は全部の試験のファイルを 1 つのプロセスで読む）。

namespace Tests\Feature\Webhook\StripeWebhookTest;

use App\Domain\Audit\ActorType;
use App\Mail\AlertMail;
use App\Mail\Guest\OrderPaidMail;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Stripe\Dto\PaymentIntentState;
use App\Support\Stripe\Dto\RefundResult;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\Exceptions\StripeTimedOut;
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
| Stripe の Webhook の受け（設計書 §12-1・M3 の計画 PR-11a・A-13・A-16・A-20）。HTTP で POST /stripe/webhook を送る。
| Stripe は FakeStripeGateway にする。署名の検証は本物と同じ物（StripePhpGateway::parseWebhookEvent）を fake の秘密で通す。
| 支払いが済んだかは、引き直した PaymentIntent で決める（D-116）。fake の既定は仮押さえ（requires_capture）。
| 返金と解除は RefundRequester が fake の createRefund・releaseAuthorization を呼ぶので、その呼び出しを assert する。
| 注文の行は DB に直に足す（factory はまだ無い）。今の時刻は 2026-12-08 01:05（UTC）。
*/

const PI = 'pi_test_webhook_1';

const SESSION = 'cs_test_webhook_1';

/**
 * 注文の行を DB に直に足す（店・現場・QR・売り手・お弁当の日も作る）。既定は決済画面を作った PENDING の注文。id を返す。
 *
 * @param  array<string, mixed>  $overrides  注文の列
 * @param  array<string, mixed>  $day  お弁当の日の列
 */
function webhookOrder(array $overrides = [], array $day = [], ?Kitchen $kitchen = null, ?Site $site = null): int
{
    $kitchen ??= Kitchen::factory()->create();
    $site ??= Site::factory()->create();
    $seller = Seller::factory()->create();

    $dayId = DB::table('service_days')->where('kitchen_id', $kitchen->id)->where('service_date', $day['service_date'] ?? '2026-12-10')->value('id')
        ?? DB::table('service_days')->insertGetId([
            'kitchen_id' => $kitchen->id,
            'service_date' => '2026-12-10',
            'cutoff_at' => '2026-12-09 03:00:00.000000',
            'created_at' => '2026-12-06 00:00:00.000000',
            'updated_at' => '2026-12-06 00:00:00.000000',
            ...$day,
        ]);

    if (! SiteQr::query()->where('site_id', $site->id)->where('kitchen_id', $kitchen->id)->exists()) {
        SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    }

    return DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => 'PENDING',
        'hold_expires_at' => '2026-12-08 01:10:00.000000',
        'checkout_session_id' => null,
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
 * Stripe が送る形のイベントの本文（決済画面）。既定は、注文 $orderId の 1,300 円の支払いが済んだ checkout.session.completed。
 *
 * @param  array<string, mixed>  $session  決済画面の項目（上書き）
 */
function webhookPayload(int $orderId, array $session = [], string $type = 'checkout.session.completed', bool $livemode = false): string
{
    return (string) json_encode([
        'id' => 'evt_test_webhook_1',
        'object' => 'event',
        'type' => $type,
        'livemode' => $livemode,
        'data' => ['object' => [
            'id' => SESSION,
            'object' => 'checkout.session',
            'status' => 'complete',
            'payment_status' => 'paid',
            'payment_intent' => PI,
            'amount_total' => 1300,
            'currency' => 'jpy',
            'client_reference_id' => (string) $orderId,
            'metadata' => ['app' => 'hirutasu', 'env' => 'testing', 'order_id' => (string) $orderId],
            'customer_details' => ['email' => 'worker@example.jp', 'name' => '現場 太郎'],
            ...$session,
        ]],
    ]);
}

/**
 * Webhook に POST する。$signature が null なら Stripe-Signature の見出しを付けない。
 */
function webhookPost(string $payload, ?string $signature): TestResponse
{
    $headers = ['CONTENT_TYPE' => 'application/json'];

    if ($signature !== null) {
        $headers['HTTP_STRIPE_SIGNATURE'] = $signature;
    }

    return test()->call('POST', '/stripe/webhook', [], [], [], $headers, $payload);
}

/**
 * 正しい署名で Webhook に POST する。
 */
function webhookSend(string $payload): TestResponse
{
    return webhookPost($payload, FakeStripeGateway::signatureFor($payload));
}

/**
 * 注文の状態の列を、cast を通さずに読む。
 *
 * @return array<string, mixed>
 */
function webhookState(int $id): array
{
    $row = DB::table('orders')->where('id', $id)
        ->first(['status', 'receipt_no', 'paid_at', 'payment_intent_id', 'checkout_session_id', 'refund_status', 'refund_id', 'capture_status', 'captured_at', 'capture_before']);
    assert($row !== null);

    return (array) $row;
}

/**
 * 注文の監査の行の [action, actor_type, metadata]（古い順）。
 *
 * @return list<array{0: string, 1: ActorType, 2: mixed}>
 */
function webhookAudits(int $id): array
{
    return array_values(AuditLog::query()->where('target_type', 'order')->where('target_id', (string) $id)->orderBy('id')->get()
        ->map(static fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->metadata])->all());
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

describe('返すもの（503・400）', function (): void {
    it('Stripe の env がそろっていなければ 503 で、署名も見ない', function (): void {
        $this->stripe = FakeStripeGateway::install(configured: false);
        $id = webhookOrder();

        webhookSend(webhookPayload($id))->assertStatus(503);

        $this->stripe->assertNothingCalled();
        expect(webhookState($id)['status'])->toBe('PENDING');
    });

    it(':dataset なら 400 で、注文を変えない', function (\Closure $send): void {
        $id = webhookOrder();

        $send(webhookPayload($id))->assertStatus(400);

        expect(webhookState($id)['status'])->toBe('PENDING')
            ->and(webhookAudits($id))->toBe([]);
        $this->stripe->assertNotCalled('createRefund');
    })->with([
        '署名の見出しが無い' => [fn (string $payload): TestResponse => webhookPost($payload, null)],
        '本文を書き換えた' => [fn (string $payload): TestResponse => webhookPost(
            str_replace('"amount_total":1300', '"amount_total":1', $payload),
            FakeStripeGateway::signatureFor($payload),
        )],
    ]);
});

describe('注文完了のメール（D-79）', function (): void {
    it('PAID にしたら、決済画面のメールへ 1 通だけ積む。再送では積まない', function (): void {
        $kitchen = Kitchen::factory()->create();
        $id = webhookOrder(['checkout_session_id' => SESSION], kitchen: $kitchen);
        DB::table('order_lines')->insert([
            'order_id' => $id,
            'menu_item_id' => MenuItem::factory()->create(['kitchen_id' => $kitchen->id])->id,
            'name' => '唐揚げ弁当',
            'unit_price' => 650,
            'sale_price' => 650,
            'tax_category' => 'REDUCED',
            'tax_rate' => 8,
            'quantity' => 2,
            'created_at' => '2026-12-08 01:00:00.000000',
        ]);
        $payload = webhookPayload($id, ['success_url' => 'https://hirutasu.example/g/order/tok&en']);

        webhookSend($payload)->assertOk();
        webhookSend($payload)->assertOk();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(OrderPaidMail::class, function (OrderPaidMail $mail): bool {
            $mail->assertHasSubject('【試験】【ひるたす】受取番号 A-0001・12/10（木）のお弁当');
            $mail->assertSeeInOrderInText([
                'これは試験の注文です。お金は動いていません。',
                '受取番号: A-0001',
                'お届け: 12/10（木） 午前中',
                '・唐揚げ弁当 × 2　1,300 円',
                '合計 1,300 円（税込・送料込み）',
                '取り消しは 12/9（水）12:00 までです。',
                'https://hirutasu.example/g/order/tok&en',
            ], false);

            return $mail->hasTo('worker@example.jp');
        });
    });

    it('本物の注文には試験の印を付けず、完了画面の URL が無ければ取り消しの案内を出さない', function (): void {
        $this->stripe = FakeStripeGateway::install(live: true);
        $id = webhookOrder(['livemode' => true]);

        webhookSend(webhookPayload($id, livemode: true))->assertOk();

        Mail::assertQueued(OrderPaidMail::class, function (OrderPaidMail $mail): bool {
            $mail->assertHasSubject('【ひるたす】受取番号 A-0001・12/10（木）のお弁当');
            $mail->assertDontSeeInText('試験');
            $mail->assertDontSeeInText('取り消し');

            return true;
        });
    });

    it('締切の後に支払いが届いた注文には、取り消しを案内しない', function (): void {
        $id = webhookOrder(day: ['cutoff_at' => '2026-12-08 01:04:00.000000']);

        webhookSend(webhookPayload($id, ['success_url' => 'https://hirutasu.example/g/order/token']))->assertOk();

        Mail::assertQueued(OrderPaidMail::class, function (OrderPaidMail $mail): bool {
            $mail->assertSeeInText('https://hirutasu.example/g/order/token');
            $mail->assertDontSeeInText('取り消し');

            return true;
        });
    });

    it('メールが無ければ送らず、積めなくても PAID のまま 200 を返し、ログに宛先を出さない', function (): void {
        $noMail = webhookOrder(['checkout_session_id' => 'cs_test_a']);
        webhookSend(webhookPayload($noMail, ['id' => 'cs_test_a', 'payment_intent' => 'pi_test_a', 'customer_details' => null]))->assertOk();
        Mail::assertNothingQueued();

        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('worker@example.jp に積めない'));
        $id = webhookOrder(['checkout_session_id' => SESSION]);
        webhookSend(webhookPayload($id))->assertOk();

        expect(webhookState($noMail)['status'])->toBe('PAID')
            ->and(webhookState($id)['status'])->toBe('PAID')
            ->and(implode("\n", $this->logged))->toContain('注文完了のメールをキューに積めませんでした')->not->toContain('worker@example.jp');
    });
});

describe('PAID にする', function (): void {
    it(':dataset の注文は PAID になり、受取番号 1・paid_at・PaymentIntent を書き、監査を 1 行書く', function (string $from, string $type): void {
        $id = webhookOrder(['status' => $from, 'checkout_session_id' => SESSION]);

        webhookSend(webhookPayload($id, type: $type))->assertOk()->assertContent('');

        expect(webhookState($id))->toMatchArray([
            'status' => 'PAID',
            'receipt_no' => 1,
            'paid_at' => '2026-12-08 01:05:00.000000',
            'payment_intent_id' => PI,
            'checkout_session_id' => SESSION,
            'refund_status' => null,
        ])->and(webhookAudits($id))->toEqual([
            ['order.paid', ActorType::Webhook, ['detail' => ['from' => $from, 'receiptNo' => 1, 'receiptNumber' => 'A-0001']]],
        ]);
        $this->stripe->assertNotCalled('createRefund');
    })->with([
        'PENDING（completed）' => ['PENDING', 'checkout.session.completed'],
        '期限切れの EXPIRED' => ['EXPIRED', 'checkout.session.completed'],
    ]);

    it(':dataset の支払いは、payment_status によらず PAID にし、確定の状態を書く（D-116）', function (string $paymentStatus, string $intentStatus, ?string $before, array $expected): void {
        $id = webhookOrder(['checkout_session_id' => SESSION]);
        $this->stripe->willReturn('retrievePaymentIntent', new PaymentIntentState(PI, $intentStatus, 1300, 'jpy', $before === null ? null : CarbonImmutable::parse($before, 'UTC')));

        webhookSend(webhookPayload($id, ['payment_status' => $paymentStatus]))->assertOk();

        expect($this->stripe->calls('retrievePaymentIntent'))->toBe([['paymentIntentId' => PI]])
            ->and(webhookState($id))->toMatchArray(['status' => 'PAID', 'receipt_no' => 1, 'refund_status' => null, ...$expected]);
        $this->stripe->assertNotCalled('capturePayment');
        Mail::assertQueued(OrderPaidMail::class, 1);
    })->with([
        '仮押さえ（unpaid）' => ['unpaid', 'requires_capture', '2026-12-15 01:04:00', ['capture_status' => 'AUTHORIZED', 'captured_at' => null, 'capture_before' => '2026-12-15 01:04:00.000000']],
        '仮押さえ（paid・期限が無い）' => ['paid', 'requires_capture', null, ['capture_status' => 'AUTHORIZED', 'captured_at' => null, 'capture_before' => null]],
        '切り替え前の即時決済' => ['paid', 'succeeded', null, ['capture_status' => 'CAPTURED', 'captured_at' => '2026-12-08 01:05:00.000000', 'capture_before' => null]],
    ]);

    it('PaymentIntent を引けなければ 500 を返して何も書かず（Stripe が送り直す）、再送で PAID になる', function (): void {
        $id = webhookOrder(['checkout_session_id' => SESSION]);
        $this->stripe->willThrow('retrievePaymentIntent', new StripeTimedOut('返事がありません（テスト）。'));

        webhookSend(webhookPayload($id))->assertStatus(500);
        expect(webhookState($id)['status'])->toBe('PENDING')
            ->and(webhookAudits($id))->toBe([]);

        webhookSend(webhookPayload($id))->assertOk();
        expect(webhookState($id)['status'])->toBe('PAID');
    });

    it('決済画面の ID をまだ持っていない注文（作成の tx2 の前に届いた）は、PAID にするときに届いた ID も書く', function (): void {
        $id = webhookOrder();

        webhookSend(webhookPayload($id))->assertOk();

        expect(webhookState($id))->toMatchArray([
            'status' => 'PAID',
            'receipt_no' => 1,
            'checkout_session_id' => SESSION,
            'payment_intent_id' => PI,
        ]);
    });

    it('受取番号は現場 × 店の組の通しで、日が変わっても続け、同じ店の別の現場は別の記号で 1 から振る。記号の無い組は日ごとの連番で出す', function (): void {
        $kitchen = Kitchen::factory()->create();
        $site = Site::factory()->create();
        $noCode = webhookOrder(['checkout_session_id' => 'cs_test_d']);
        SiteQr::query()->update(['receipt_code' => null]);
        $ids = [
            'a' => webhookOrder(['checkout_session_id' => 'cs_test_a'], kitchen: $kitchen, site: $site),
            'b' => webhookOrder(['checkout_session_id' => 'cs_test_b'], ['service_date' => '2026-12-11'], $kitchen, $site),
            'c' => webhookOrder(['checkout_session_id' => 'cs_test_c'], kitchen: $kitchen),
            'd' => $noCode,
        ];

        foreach ($ids as $suffix => $id) {
            webhookSend(webhookPayload($id, ['id' => 'cs_test_'.$suffix, 'payment_intent' => 'pi_test_'.$suffix]))->assertOk();
        }

        $numbers = array_map(fn (int $id): ?string => Order::query()->withoutGlobalScopes()->findOrFail($id)->receiptNumber(), $ids);
        expect($numbers)->toBe(['a' => 'A-0001', 'b' => 'A-0002', 'c' => 'C-0001', 'd' => 'No.0001']);
    });

    it('同じ日の連番（receipt_no）は 1 から順に振り、別の日・別の店は 1 から振る', function (): void {
        $kitchen = Kitchen::factory()->create();
        $first = webhookOrder(['checkout_session_id' => 'cs_test_a'], kitchen: $kitchen);
        $second = webhookOrder(['checkout_session_id' => 'cs_test_b'], kitchen: $kitchen);
        $otherDay = webhookOrder(['checkout_session_id' => 'cs_test_c'], ['service_date' => '2026-12-11'], $kitchen);
        $otherKitchen = webhookOrder(['checkout_session_id' => 'cs_test_d']);

        foreach ([[$first, 'a'], [$second, 'b'], [$otherDay, 'c'], [$otherKitchen, 'd']] as [$id, $suffix]) {
            webhookSend(webhookPayload($id, ['id' => 'cs_test_'.$suffix, 'payment_intent' => 'pi_test_'.$suffix]))->assertOk();
        }

        expect(webhookState($first)['receipt_no'])->toBe(1)
            ->and(webhookState($second)['receipt_no'])->toBe(2)
            ->and(webhookState($otherDay)['receipt_no'])->toBe(1)
            ->and(webhookState($otherKitchen)['receipt_no'])->toBe(1);
    });

    it('同じ通知の再送は、同じ受取番号のまま何も書かない', function (): void {
        $id = webhookOrder(['checkout_session_id' => SESSION]);
        $payload = webhookPayload($id);

        webhookSend($payload)->assertOk();
        $this->travel(5)->minutes();
        webhookSend($payload)->assertOk();

        expect(webhookState($id))->toMatchArray(['status' => 'PAID', 'receipt_no' => 1, 'paid_at' => '2026-12-08 01:05:00.000000'])
            ->and(webhookAudits($id))->toHaveCount(1);
        $this->stripe->assertNotCalled('createRefund');
    });

    it('既に PAID なら、後から店を止めても取り消さない（PAID を先に見る・Q-20）', function (): void {
        $id = webhookOrder(['checkout_session_id' => SESSION]);
        webhookSend(webhookPayload($id))->assertOk();

        DB::table('kitchens')->where('id', DB::table('orders')->where('id', $id)->value('kitchen_id'))->update(['status' => 'SUSPENDED', 'approved_via' => 'AUTO', 'suspended_at' => '2026-12-08 01:00:00.000000']);
        webhookSend(webhookPayload($id))->assertOk();

        expect(webhookState($id))->toMatchArray(['status' => 'PAID', 'receipt_no' => 1, 'refund_status' => null]);
        $this->stripe->assertNotCalled('createRefund');
    });

    it('店が公開を外しただけなら返金せず PAID にする（返金するのは SUSPENDED だけ・Q-20）', function (): void {
        $kitchen = Kitchen::factory()->create();
        DB::table('kitchens')->where('id', $kitchen->id)->update(['status' => 'APPROVED', 'approved_via' => 'AUTO', 'published_at' => null]);
        $id = webhookOrder(kitchen: $kitchen);

        webhookSend(webhookPayload($id))->assertOk();

        expect(webhookState($id)['status'])->toBe('PAID');
        $this->stripe->assertNotCalled('createRefund');
    });

    it('締切の時刻を過ぎていても、日が OPEN なら PAID にする（時刻でなく日の状態で決める）', function (): void {
        $id = webhookOrder(day: ['cutoff_at' => '2026-12-07 03:00:00.000000']);

        webhookSend(webhookPayload($id))->assertOk();

        expect(webhookState($id))->toMatchArray(['status' => 'PAID', 'receipt_no' => 1, 'payment_intent_id' => PI]);
    });
});

describe('取り消して仮押さえを解除する（D-116）', function (): void {
    it(':dataset に届いた仮押さえは CANCELED にし、返金でなく解除を 1 回頼む。再送では頼まない', function (array $day, bool $suspended, string $reason): void {
        $kitchen = Kitchen::factory()->create();

        if ($suspended) {
            DB::table('kitchens')->where('id', $kitchen->id)->update(['status' => 'SUSPENDED', 'approved_via' => 'AUTO', 'suspended_at' => '2026-12-08 01:00:00.000000']);
        }

        $id = webhookOrder([], $day, $kitchen);

        webhookSend(webhookPayload($id))->assertOk();
        // 引き直しの返事が解除より前の物（requires_capture）でも、RELEASED から戻さない
        webhookSend(webhookPayload($id))->assertOk();

        expect($this->stripe->calls('releaseAuthorization'))->toHaveCount(1)
            ->and($this->stripe->calls('releaseAuthorization')[0])->toMatchArray(['orderId' => $id, 'paymentIntentId' => PI])
            ->and(webhookState($id))->toMatchArray([
                'status' => 'CANCELED',
                'receipt_no' => null,
                'paid_at' => null,
                'payment_intent_id' => PI,
                'capture_status' => 'RELEASED',
                'captured_at' => null,
                'refund_status' => null,
                'refund_id' => null,
            ])
            ->and(webhookAudits($id))->toEqual([
                ['order.canceled', ActorType::Webhook, ['detail' => ['from' => 'PENDING', 'reason' => $reason]]],
                ['order.released', ActorType::Webhook, ['detail' => ['captureStatus' => 'RELEASED']]],
            ]);
        $this->stripe->assertNotCalled('createRefund');
        Mail::assertNothingQueued();
    })->with([
        '締めた日（CLOSED）の PENDING' => [['status' => 'CLOSED'], false, 'day_not_open'],
        '止めた店（SUSPENDED）の PENDING' => [[], true, 'kitchen_suspended'],
    ]);
});

describe('取り消して返金する（切り替え前の即時決済の決済画面）', function (): void {
    beforeEach(function (): void {
        // 再送の分も積む
        $this->stripe->willReturn('retrievePaymentIntent', new PaymentIntentState(PI, 'succeeded', 1300, 'jpy'));
        $this->stripe->willReturn('retrievePaymentIntent', new PaymentIntentState(PI, 'succeeded', 1300, 'jpy'));
    });

    it(':dataset に届いた支払いは CANCELED にし、PaymentIntent を書いて、返金を 1 回頼む', function (array $day, bool $suspended, string $reason): void {
        $kitchen = Kitchen::factory()->create();

        if ($suspended) {
            DB::table('kitchens')->where('id', $kitchen->id)->update(['status' => 'SUSPENDED', 'approved_via' => 'AUTO', 'suspended_at' => '2026-12-08 01:00:00.000000']);
        }

        $id = webhookOrder([], $day, $kitchen);
        $this->stripe->willReturn('createRefund', new RefundResult('re_test_webhook', 'pending'));

        webhookSend(webhookPayload($id))->assertOk();

        $this->stripe->assertCalled('createRefund');
        expect($this->stripe->calls('createRefund')[0])->toBe(['orderId' => $id, 'paymentIntentId' => PI])
            ->and(webhookState($id))->toMatchArray([
                'status' => 'CANCELED',
                'receipt_no' => null,
                'paid_at' => null,
                // 注文の行はまだ決済画面の ID を持っていない（既定の NULL）ので、届いた ID を書く
                'checkout_session_id' => SESSION,
                'payment_intent_id' => PI,
                'refund_status' => 'PENDING',
                'refund_id' => 're_test_webhook',
                'capture_status' => 'CAPTURED',
                'captured_at' => '2026-12-08 01:05:00.000000',
            ])
            ->and(webhookAudits($id))->toEqual([
                ['order.canceled', ActorType::Webhook, ['detail' => ['from' => 'PENDING', 'reason' => $reason]]],
                ['order.refund_requested', ActorType::Webhook, ['detail' => ['refundStatus' => 'PENDING']]],
            ]);
    })->with([
        '締めた日（CLOSED）の PENDING' => [['status' => 'CLOSED'], false, 'day_not_open'],
        '止めた店（SUSPENDED）の PENDING' => [[], true, 'kitchen_suspended'],
    ]);

    it('取消済み（CANCELED）の注文に届いたら、PAID に戻さず返金を頼む（もう頼んであれば頼まない）', function (): void {
        $id = webhookOrder(['status' => 'CANCELED', 'refund_status' => 'PENDING', 'payment_intent_id' => PI, 'checkout_session_id' => SESSION]);

        webhookSend(webhookPayload($id))->assertOk();

        $this->stripe->assertCalled('createRefund');
        expect(webhookState($id))->toMatchArray(['status' => 'CANCELED', 'refund_status' => 'PENDING'])
            // 状態は変わらないので、取消の監査は書かない（返金の依頼の 1 行だけ）
            ->and(array_column(webhookAudits($id), 0))->toBe(['order.refund_requested']);

        // 再送: もう refund_id があるので頼まない
        webhookSend(webhookPayload($id))->assertOk();
        $this->stripe->assertCalled('createRefund');
    });

    it('返金の依頼が通らなくても、CANCELED と PaymentIntent は残り、200 を返す', function (): void {
        $id = webhookOrder(day: ['status' => 'CLOSED']);
        $this->stripe->willThrow('createRefund', new StripeRequestFailed('Stripe が要求を断りました（テスト）。'));

        webhookSend(webhookPayload($id))->assertOk();

        $this->stripe->assertCalled('createRefund');
        expect(webhookState($id))->toMatchArray([
            'status' => 'CANCELED',
            'payment_intent_id' => PI,
            'refund_status' => 'PENDING',
            'refund_id' => null,
        ]);
    });
});

describe('金額の照らし（A-13）', function (): void {
    it(':dataset なら PAID にせず、監査を書き、アラートを出す（決済の ID を書かない）', function (array $session, array $detail): void {
        $id = webhookOrder(['checkout_session_id' => SESSION]);

        webhookSend(webhookPayload($id, $session))->assertOk();

        expect(webhookState($id))->toMatchArray(['status' => 'PENDING', 'receipt_no' => null, 'payment_intent_id' => null])
            ->and(webhookAudits($id))->toEqual([
                ['order.payment_amount_mismatch', ActorType::Webhook, ['detail' => ['orderAmount' => 1300, ...$detail]]],
            ]);
        $this->stripe->assertNotCalled('createRefund');
        Mail::assertQueuedCount(1);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('alert@hirutasu.example.jp')
            && str_contains($mail->alertSubject, "注文 {$id}")
            && ! str_contains($mail->alertSubject.$mail->alertBody, PI)
            && ! str_contains($mail->alertSubject.$mail->alertBody, SESSION));
    })->with([
        '金額が少ない' => [['amount_total' => 1299], ['amountTotal' => 1299, 'currency' => 'jpy']],
        '金額が多い' => [['amount_total' => 1301], ['amountTotal' => 1301, 'currency' => 'jpy']],
        '通貨が円でない' => [['currency' => 'usd'], ['amountTotal' => 1300, 'currency' => 'usd']],
    ]);
});

describe('扱わない通知（A-20・200 で何もしない）', function (): void {
    it(':dataset なら 200 で、注文を変えず、Stripe も呼ばず、ログに ID を出さない', function (\Closure $payload, array $order): void {
        $id = webhookOrder(['status' => 'CANCELED', 'refund_status' => 'PENDING', ...$order]);

        webhookSend($payload($id))->assertOk();

        expect(webhookState($id))->toMatchArray(['status' => 'CANCELED', 'refund_status' => 'PENDING', 'refund_id' => null])
            ->and(webhookAudits($id))->toBe([]);
        $this->stripe->assertNotCalled('createRefund');
        Mail::assertNothingQueued();

        $log = implode("\n", $this->logged);
        expect($log)->not->toContain(PI)->not->toContain(SESSION)->not->toContain('evt_test_webhook_1')
            ->not->toContain('worker@example.jp')->not->toContain((string) $id);
    })->with([
        '別の app の印' => [fn (int $id): string => webhookPayload($id, ['metadata' => ['app' => 'atlas', 'env' => 'testing', 'order_id' => (string) $id]]), []],
        '別の環境（env）' => [fn (int $id): string => webhookPayload($id, ['metadata' => ['app' => 'hirutasu', 'env' => 'production', 'order_id' => (string) $id]]), []],
        '決済画面の ID が注文と違う' => [fn (int $id): string => webhookPayload($id), ['checkout_session_id' => 'cs_test_other']],
        'PaymentIntent が注文と違う' => [fn (int $id): string => webhookPayload($id), ['payment_intent_id' => 'pi_test_other']],
        'PaymentIntent が無い' => [fn (int $id): string => webhookPayload($id, ['payment_intent' => null]), []],
    ]);

    it('引き直した PaymentIntent が :dataset なら、payment_status が paid でも 200 で何もしない', function (string $status): void {
        $id = webhookOrder(['checkout_session_id' => SESSION]);
        $this->stripe->willReturn('retrievePaymentIntent', new PaymentIntentState(PI, $status, 1300, 'jpy'));

        webhookSend(webhookPayload($id))->assertOk();

        expect(webhookState($id))->toMatchArray(['status' => 'PENDING', 'payment_intent_id' => null, 'capture_status' => null])
            ->and(webhookAudits($id))->toBe([])
            ->and(implode("\n", $this->logged))->toContain('支払いが済んでいない')->not->toContain(PI);
        Mail::assertNothingQueued();
    })->with(['processing', 'canceled']);

    it('知らない注文 ID なら 200 で、何も書かず、注文 ID だけのアラートを出す（払われたのに注文が無い）', function (): void {
        $id = webhookOrder(['checkout_session_id' => SESSION]);
        $unknown = $id + 1000;

        webhookSend(webhookPayload($id, ['client_reference_id' => null, 'metadata' => ['app' => 'hirutasu', 'env' => 'testing', 'order_id' => (string) $unknown]]))
            ->assertOk();

        expect(webhookState($id)['status'])->toBe('PENDING')
            ->and(DB::table('audit_logs')->count())->toBe(0)
            ->and($this->logged)->toContain('warning 支払いが届いた注文が見つかりません。 []');
        $this->stripe->assertNotCalled('createRefund');
        Mail::assertQueuedCount(1);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('alert@hirutasu.example.jp')
            && str_contains($mail->alertSubject, "注文 {$unknown}")
            && ! str_contains($mail->alertSubject.$mail->alertBody, PI)
            && ! str_contains($mail->alertSubject.$mail->alertBody, SESSION)
            && ! str_contains($mail->alertSubject.$mail->alertBody, 'worker@example.jp'));

        // 注文 ID はアラートに出す（RefreshDatabase の tx の中なので Alert が件名と本文を critical にも残す）。決済の ID は出さない
        $log = implode("\n", $this->logged);
        expect($log)->not->toContain(PI)->not->toContain(SESSION)->not->toContain('worker@example.jp');
    });

    it('今の鍵が live なら、livemode=false の通知を扱わず、livemode=true の通知を扱う', function (): void {
        $this->stripe = FakeStripeGateway::install(live: true);
        $id = webhookOrder(['livemode' => true]);

        webhookSend(webhookPayload($id))->assertOk();
        expect(webhookState($id)['status'])->toBe('PENDING');

        webhookSend(webhookPayload($id, livemode: true))->assertOk();
        expect(webhookState($id)['status'])->toBe('PAID');
    });
});

it('customer_details（メール・名前）を注文と監査に写さない', function (): void {
    $id = webhookOrder();

    webhookSend(webhookPayload($id))->assertOk();

    $order = json_encode(DB::table('orders')->where('id', $id)->first(), JSON_UNESCAPED_UNICODE);
    $audits = json_encode(DB::table('audit_logs')->get(), JSON_UNESCAPED_UNICODE);
    $log = implode("\n", $this->logged);

    expect(webhookState($id)['status'])->toBe('PAID')
        ->and($order.$audits.$log)->not->toContain('worker@example.jp')->not->toContain('現場 太郎');
});

it('読みの順: 注文から日を知るのは tx の外で、tx の最初の読みはお弁当の日の行の FOR UPDATE、次が注文の行の FOR UPDATE', function (): void {
    $id = webhookOrder(['checkout_session_id' => SESSION]);
    // RefreshDatabase の tx が 1 段ある。業務の tx はその中の 2 段目
    $base = DB::transactionLevel();
    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries, $base): void {
        $queries[] = [DB::transactionLevel() > $base, strtolower($query->sql)];
    });

    webhookSend(webhookPayload($id))->assertOk();

    $outside = array_values(array_map(static fn (array $q): string => $q[1], array_filter($queries, static fn (array $q): bool => ! $q[0])));
    $inside = array_values(array_map(static fn (array $q): string => $q[1], array_filter($queries, static fn (array $q): bool => $q[0])));

    expect(array_filter($outside, static fn (string $sql): bool => str_contains($sql, 'from `orders`')))->toHaveCount(1)
        ->and($inside[0])->toStartWith('select * from `service_days`')->toEndWith('for update')
        ->and($inside[1])->toStartWith('select * from `orders`')->toEndWith('for update')
        ->and(webhookState($id)['status'])->toBe('PAID');
});
