<?php

declare(strict_types=1);

// 助けの関数を、このファイルだけの名前空間に置く（Pest は全部の試験のファイルを 1 つのプロセスで読む）。

namespace Tests\Feature\Order\RefundRequesterTest;

use App\Domain\Audit\ActorType;
use App\Jobs\RequestRefund;
use App\Mail\AlertMail;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Scopes\KitchenScope;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Services\Order\RefundRequester;
use App\Support\Stripe\Dto\PaymentIntentState;
use App\Support\Stripe\Dto\RefundResult;
use App\Support\Stripe\Exceptions\AlreadyRefunded;
use App\Support\Stripe\Exceptions\StripeIdempotencyConflict;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\Exceptions\StripeTimedOut;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\FakeStripeGateway;

uses(RefreshDatabase::class);

/*
| 返金の依頼（設計書 §12-1・M3 の計画 A-6・A-16・PR-9）。Stripe は FakeStripeGateway にして、呼んだかと引数を assert する。
| 冪等キー（hirutasu:<APP_ENV>:refund:<注文 ID>）と metadata（app・env・order_id）は StripePhpGateway が付ける。
| その形は tests/Feature/Support/StripePhpGatewayTest.php が本物の HTTP の記録で確かめている。ここでは注文 ID と PaymentIntent を渡すことを見る。
| 注文の行は DB に直に足す（factory はまだ無い）。
*/

/**
 * 注文の行を DB に直に足す（お弁当の日と QR も作る）。既定は「取り消して返金を待つ」注文。id を返す。
 *
 * @param  array<string, mixed>  $overrides
 */
function refundOrder(array $overrides = []): int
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
        'status' => 'CANCELED',
        'hold_expires_at' => '2026-12-08 01:10:00.000000',
        'livemode' => false,
        'payment_intent_id' => 'pi_test_'.Str::random(12),
        'amount' => 1300,
        'refund_status' => 'PENDING',
        'refund_id' => null,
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
 * 注文の行（店の文脈を張らずに引く。テストは app の外なので scope を外してよい）。
 */
function refundOrderModel(int $id): Order
{
    return Order::query()->withoutGlobalScope(KitchenScope::class)->findOrFail($id);
}

/**
 * 返金の状態の列を、cast を通さずに読む。
 *
 * @return array{status: string, refund_status: ?string, refund_id: ?string}
 */
function refundState(int $id): array
{
    $row = DB::table('orders')->where('id', $id)->first(['status', 'refund_status', 'refund_id']);
    assert($row !== null);

    return ['status' => $row->status, 'refund_status' => $row->refund_status, 'refund_id' => $row->refund_id];
}

/**
 * 確定と返金の状態の列を、cast を通さずに読む。
 *
 * @return array<string, mixed>
 */
function captureState(int $id): array
{
    return (array) DB::table('orders')->where('id', $id)->first(['capture_status', 'captured_at', 'refund_status', 'refund_id']);
}

/**
 * 注文の監査の行（古い順）。
 *
 * @return list<AuditLog>
 */
function refundAudits(int $id): array
{
    /** @var list<AuditLog> */
    return AuditLog::query()->where('target_type', 'order')->where('target_id', (string) $id)->orderBy('id')->get()->all();
}

function requester(): RefundRequester
{
    return app(RefundRequester::class);
}

beforeEach(function (): void {
    config(['hirutasu.alert_email' => 'alert@hirutasu.example.jp']);
    Mail::fake();
    $this->stripe = FakeStripeGateway::install();
});

it('取り消した注文の返金を、注文 ID と PaymentIntent で 1 回頼み、結果と監査を書く', function (): void {
    $id = refundOrder(['payment_intent_id' => 'pi_test_request']);
    $this->stripe->willReturn('createRefund', new RefundResult('re_test_1', 'pending'));

    requester()->request(refundOrderModel($id), ActorType::Webhook);

    $this->stripe->assertCalled('createRefund');
    expect($this->stripe->calls('createRefund')[0])->toBe(['orderId' => $id, 'paymentIntentId' => 'pi_test_request'])
        ->and(refundState($id))->toBe(['status' => 'CANCELED', 'refund_status' => 'PENDING', 'refund_id' => 're_test_1']);

    $audits = refundAudits($id);
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->actor_type)->toBe(ActorType::Webhook)
        ->and($audits[0]->actor_id)->toBeNull()
        ->and($audits[0]->action)->toBe('order.refund_requested')
        // metadata は返金の状態だけ（PII・IP・決済の ID を書かない）
        ->and($audits[0]->metadata)->toBe(['detail' => ['refundStatus' => 'PENDING']]);

    Mail::assertNothingQueued();
});

it('Stripe の返事の状態（:dataset）を、返金の状態にする', function (string $stripeStatus, string $expected): void {
    $id = refundOrder();
    $this->stripe->willReturn('createRefund', new RefundResult('re_test_1', $stripeStatus));

    requester()->request(refundOrderModel($id), ActorType::Cron);

    expect(refundState($id)['refund_status'])->toBe($expected)
        ->and(refundAudits($id)[0]->metadata)->toBe(['detail' => ['refundStatus' => $expected]]);
    Mail::assertNothingQueued();
})->with([
    'succeeded' => ['succeeded', 'SUCCEEDED'],
]);

it('Stripe が :dataset にしたら FAILED にしてアラートを出す（PII と決済の ID は書かない）', function (string $stripeStatus): void {
    $id = refundOrder(['payment_intent_id' => 'pi_test_failed']);
    $this->stripe->willReturn('createRefund', new RefundResult('re_test_failed', $stripeStatus));

    requester()->request(refundOrderModel($id), ActorType::Guest);

    expect(refundState($id))->toBe(['status' => 'CANCELED', 'refund_status' => 'FAILED', 'refund_id' => 're_test_failed'])
        ->and(refundAudits($id)[0]->metadata)->toBe(['detail' => ['refundStatus' => 'FAILED']]);

    Mail::assertQueuedCount(1);
    Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('alert@hirutasu.example.jp')
        && str_contains($mail->alertSubject, '返金が失敗しました')
        && str_contains($mail->alertBody, "注文 {$id}")
        && ! str_contains($mail->alertSubject.$mail->alertBody, 'pi_test_failed')
        && ! str_contains($mail->alertSubject.$mail->alertBody, 're_test_failed'));
})->with(['failed', 'canceled']);

it('返金が :dataset なら Stripe を呼ばず、何も書かない', function (array $state): void {
    $id = refundOrder($state);
    $before = refundState($id);

    requester()->request(refundOrderModel($id), ActorType::Cron);

    $this->stripe->assertNothingCalled();
    expect(refundState($id))->toBe($before)
        ->and(refundAudits($id))->toBe([]);
    Mail::assertNothingQueued();
})->with([
    '済んでいる（SUCCEEDED）' => [['refund_status' => 'SUCCEEDED', 'refund_id' => null]],
    'もう頼んである（refund_id あり・PENDING）' => [['refund_status' => 'PENDING', 'refund_id' => 're_test_asked']],
    '失敗した（FAILED・自動でやり直さない）' => [['refund_status' => 'FAILED', 'refund_id' => 're_test_failed']],
]);

it('CANCELED への支払いの再送を 2 回送っても、返金を頼むのは 1 回だけ', function (): void {
    $id = refundOrder();
    // Webhook の 2 回の受けは、どちらも頼む前に読んだ注文を渡しうる（同じ古いモデルを 2 回渡す）
    $stale = refundOrderModel($id);

    requester()->request($stale, ActorType::Webhook);
    requester()->request($stale, ActorType::Webhook);

    $this->stripe->assertCalled('createRefund', 1);
    expect(refundAudits($id))->toHaveCount(1);
});

it('取り消していない注文（PAID）は返金を頼まない', function (): void {
    $id = refundOrder(['status' => 'PAID', 'receipt_no' => 1, 'paid_at' => '2026-12-08 01:05:00.000000', 'refund_status' => null]);

    requester()->request(refundOrderModel($id), ActorType::Cron);

    $this->stripe->assertNothingCalled();
    expect(refundState($id)['refund_status'])->toBeNull();
});

it('payment_intent_id が無ければ頼まず、アラートだけを出す', function (): void {
    $id = refundOrder(['payment_intent_id' => null]);
    $before = refundState($id);

    requester()->request(refundOrderModel($id), ActorType::Webhook);

    $this->stripe->assertNotCalled('createRefund');
    expect(refundState($id))->toBe($before)
        ->and(refundAudits($id))->toBe([]);
    Mail::assertQueuedCount(1);
    Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => str_contains($mail->alertSubject, '返金を頼めません')
        && str_contains($mail->alertBody, 'payment_intent_id'));
});

it('注文の Stripe のアカウントが今のアカウントと違えば頼まず、アラートを出す', function (): void {
    $id = refundOrder(['stripe_account_id' => 'acct_old_account', 'payment_intent_id' => 'pi_test_other']);
    $before = refundState($id);

    requester()->request(refundOrderModel($id), ActorType::Cron);

    $this->stripe->assertNotCalled('createRefund');
    expect(refundState($id))->toBe($before);
    Mail::assertQueuedCount(1);
    Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => str_contains($mail->alertSubject, '返金を頼めません')
        && str_contains($mail->alertBody, 'アカウント')
        && ! str_contains($mail->alertSubject.$mail->alertBody, 'acct_')
        && ! str_contains($mail->alertSubject.$mail->alertBody, 'pi_test_other'));
});

it('Stripe の鍵がそろっていなければ頼まず、依頼し損ねのまま残す（アラートは出さない）', function (): void {
    $this->stripe->configured = false;
    $id = refundOrder();
    $before = refundState($id);

    requester()->request(refundOrderModel($id), ActorType::Cron);

    $this->stripe->assertNotCalled('createRefund');
    expect(refundState($id))->toBe($before);
    Mail::assertNothingQueued();
});

it('「返金済み」の返事は FAILED にせず SUCCEEDED にし（返金の ID は無いまま）、監査を 1 行書き、拾い直しでもう頼まない', function (): void {
    $id = refundOrder();
    $this->stripe->willThrow('createRefund', new AlreadyRefunded('もう返金済みです。', 400, 'charge_already_refunded'));

    requester()->request(refundOrderModel($id), ActorType::Cron);

    $this->stripe->assertCalled('createRefund');
    expect(refundState($id))->toBe(['status' => 'CANCELED', 'refund_status' => 'SUCCEEDED', 'refund_id' => null]);

    $audits = refundAudits($id);
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->action)->toBe('order.refund_requested')
        ->and($audits[0]->actor_type)->toBe(ActorType::Cron)
        ->and($audits[0]->metadata)->toBe(['detail' => ['refundStatus' => 'SUCCEEDED', 'alreadyRefunded' => true]]);
    Mail::assertNothingQueued();

    // 拾い直し（同じ関数）が来ても、もう頼まない
    requester()->request(refundOrderModel($id), ActorType::Cron);

    $this->stripe->assertCalled('createRefund', 1);
    expect(refundAudits($id))->toHaveCount(1);
});

it('「返金済み」の返事を受ける間に Webhook が :dataset を書いていたら、書き換えない（監査も書かない）', function (array $written): void {
    $id = refundOrder();
    $this->stripe->willThrow('createRefund', new AlreadyRefunded('もう返金済みです。', 400, 'charge_already_refunded'));
    $order = refundOrderModel($id);

    // 注文を引き直した直後（頼む前）に、Webhook が書いた形にする（引き直しの前に書くと、そもそも頼まない）
    $done = false;
    DB::listen(static function (QueryExecuted $query) use (&$done, $id, $written): void {
        if (! $done && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, '`orders`')) {
            $done = true;
            DB::table('orders')->where('id', $id)->update($written);
        }
    });

    requester()->request($order, ActorType::Cron);

    expect(refundState($id))->toMatchArray($written)
        ->and(refundAudits($id))->toBe([]);
})->with([
    'FAILED と返金の ID' => [['refund_status' => 'FAILED', 'refund_id' => 're_test_webhook']],
]);

it(':dataset のときは例外を外へ出さず依頼し損ねとして残し、次の拾い直しで頼み直す', function (StripeRequestFailed $error): void {
    $id = refundOrder();
    $this->stripe->willThrow('createRefund', $error);

    requester()->request(refundOrderModel($id), ActorType::Guest);

    expect(refundState($id))->toBe(['status' => 'CANCELED', 'refund_status' => 'PENDING', 'refund_id' => null])
        ->and(refundAudits($id))->toBe([]);
    Mail::assertNothingQueued();

    // 拾い直し（同じ関数・同じ引数）
    $this->stripe->willReturn('createRefund', new RefundResult('re_test_retry', 'pending'));
    requester()->request(refundOrderModel($id), ActorType::Cron);

    $this->stripe->assertCalled('createRefund', 2);
    expect($this->stripe->calls('createRefund')[1])->toBe($this->stripe->calls('createRefund')[0])
        ->and(refundState($id)['refund_id'])->toBe('re_test_retry');
    $this->stripe->assertQueueEmpty();
})->with([
    '同じ冪等キーの 409' => [new StripeIdempotencyConflict('処理中です。', 409, 'idempotency_key_in_use')],
    '打ち切り' => [new StripeTimedOut('返事がありません。')],
]);

it('頼んでいる間に Webhook が SUCCEEDED を書いていたら、返事の pending で戻さない', function (): void {
    $id = refundOrder();
    $this->stripe->willReturn('createRefund', new RefundResult('re_test_1', 'pending'));
    $order = refundOrderModel($id);

    // RefundRequester が注文を引いた直後（頼む前）に、refund.updated の Webhook が SUCCEEDED を書いた形を作る
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($id, &$done): void {
        if (! $done && str_starts_with($query->sql, 'select') && str_contains($query->sql, '`orders`')) {
            $done = true;
            DB::table('orders')->where('id', $id)->update(['refund_status' => 'SUCCEEDED', 'refund_id' => 're_test_1']);
        }
    });

    requester()->request($order, ActorType::Cron);

    $this->stripe->assertCalled('createRefund');
    expect(refundState($id)['refund_status'])->toBe('SUCCEEDED')
        ->and(refundAudits($id))->toBe([]);
});

it('依頼が 2 本重なって同じ返事（:dataset）が戻っても、監査とアラートは 1 回だけ', function (string $stripeStatus, int $alerts): void {
    $id = refundOrder();
    // 同じ冪等キーなので、Stripe は 2 本に同じ返金を返す
    $this->stripe->willReturn('createRefund', new RefundResult('re_test_same', $stripeStatus));
    $this->stripe->willReturn('createRefund', new RefundResult('re_test_same', $stripeStatus));

    // 1 本目が注文を引いた直後（頼む前）に、2 本目（Webhook の再送・拾い直しなど）が最後まで走った形を作る
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($id, &$done): void {
        if (! $done && str_starts_with($query->sql, 'select') && str_contains($query->sql, '`orders`')) {
            $done = true;
            requester()->requestById($id, ActorType::Webhook);
        }
    });

    requester()->requestById($id, ActorType::Cron);

    $this->stripe->assertCalled('createRefund', 2);
    $audits = refundAudits($id);
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->actor_type)->toBe(ActorType::Webhook)
        ->and(refundState($id)['refund_id'])->toBe('re_test_same');
    Mail::assertQueuedCount($alerts);
})->with([
    'failed' => ['failed', 1],
]);

describe('仮押さえの解除（D-116）', function (): void {
    beforeEach(function (): void {
        $this->id = refundOrder(['payment_intent_id' => 'pi_test_release', 'refund_status' => null, 'capture_status' => 'RELEASING']);
    });

    it('RELEASING なら返金でなく解除を頼み、RELEASED にする。もう 1 回来ても、解除も返金も頼まない', function (): void {
        requester()->requestById($this->id, ActorType::Guest);
        requester()->requestById($this->id, ActorType::Cron);

        expect($this->stripe->calls('releaseAuthorization'))->toBe([['orderId' => $this->id, 'paymentIntentId' => 'pi_test_release', 'attempt' => CarbonImmutable::parse('2026-12-08 01:00:00', 'UTC')->format('Uu')]])
            ->and(captureState($this->id))->toBe(['capture_status' => 'RELEASED', 'captured_at' => null, 'refund_status' => null, 'refund_id' => null]);
        $this->stripe->assertNotCalled('createRefund');

        $audits = refundAudits($this->id);
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('order.released')
            ->and($audits[0]->actor_type)->toBe(ActorType::Guest)
            ->and($audits[0]->metadata)->toBe(['detail' => ['captureStatus' => 'RELEASED']]);
        Mail::assertNothingQueued();
    });

    it('断られても、引き直して canceled（期限切れなど）なら RELEASED にする', function (): void {
        $this->stripe->willThrow('releaseAuthorization', new StripeRequestFailed('断られました。', 400));
        $this->stripe->willReturn('retrievePaymentIntent', new PaymentIntentState('pi_test_release', 'canceled', 1300, 'jpy'));

        requester()->requestById($this->id, ActorType::Cron);

        expect(captureState($this->id)['capture_status'])->toBe('RELEASED');
        $this->stripe->assertNotCalled('createRefund');
    });

    it('断られて、引き直すと確定済み（succeeded）だったら、CAPTURED に直して返金を頼む', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-08 01:05:00', 'UTC'));
        $this->stripe->willThrow('releaseAuthorization', new StripeRequestFailed('断られました。', 400));
        $this->stripe->willReturn('retrievePaymentIntent', new PaymentIntentState('pi_test_release', 'succeeded', 1300, 'jpy'));
        $this->stripe->willReturn('createRefund', new RefundResult('re_test_1', 'pending'));

        requester()->requestById($this->id, ActorType::Cron);

        $this->stripe->assertCalled('releaseAuthorization');
        expect($this->stripe->calls('createRefund'))->toBe([['orderId' => $this->id, 'paymentIntentId' => 'pi_test_release']])
            ->and(captureState($this->id))->toBe([
                'capture_status' => 'CAPTURED',
                'captured_at' => '2026-12-08 01:05:00.000000',
                'refund_status' => 'PENDING',
                'refund_id' => 're_test_1',
            ])
            ->and(array_map(static fn (AuditLog $log): string => $log->action, refundAudits($this->id)))->toBe(['order.release_rejected', 'order.refund_requested']);
    });

    it(':dataset なら例外を外へ出さず RELEASING のまま残し、返金を頼まない。頼み直しは別の試行の印で頼む', function (StripeRequestFailed $error, int $retrieved): void {
        // 引き直しの既定の返事は requires_capture（まだ仮押さえ中）
        $this->stripe->willThrow('releaseAuthorization', $error);

        requester()->requestById($this->id, ActorType::Cron);

        $this->stripe->assertCalled('retrievePaymentIntent', $retrieved);
        $this->stripe->assertNotCalled('createRefund');
        expect(captureState($this->id))->toBe(['capture_status' => 'RELEASING', 'captured_at' => null, 'refund_status' => null, 'refund_id' => null])
            ->and(refundAudits($this->id))->toBe([]);
        Mail::assertNothingQueued();

        requester()->requestById($this->id, ActorType::Cron);

        expect(array_unique(array_column($this->stripe->calls('releaseAuthorization'), 'attempt')))->toHaveCount(2)
            ->and(captureState($this->id)['capture_status'])->toBe('RELEASED');
    })->with([
        '断られて、まだ仮押さえ中' => [new StripeRequestFailed('断られました。', 400), 1],
        '同じ冪等キーの 409' => [new StripeIdempotencyConflict('処理中です。', 409, 'idempotency_key_in_use'), 0],
        '打ち切り' => [new StripeTimedOut('返事がありません。'), 0],
    ]);

    it('今と違う Stripe のアカウントの注文は、解除を頼まず、アラートを出す', function (): void {
        DB::table('orders')->where('id', $this->id)->update(['stripe_account_id' => 'acct_old_account']);

        requester()->requestById($this->id, ActorType::Guest);

        $this->stripe->assertNothingCalled();
        Mail::assertQueuedCount(1);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => str_contains($mail->alertSubject, '仮押さえの解除を頼めません'));
    });
});

it('RequestRefund のジョブは、店の文脈なしで注文 ID から返金を頼み、積んだ側を監査に書く', function (): void {
    $id = refundOrder(['payment_intent_id' => 'pi_test_job']);

    RequestRefund::dispatch($id, ActorType::Guest);

    $this->stripe->assertCalled('createRefund');
    expect($this->stripe->calls('createRefund')[0])->toBe(['orderId' => $id, 'paymentIntentId' => 'pi_test_job'])
        ->and(refundState($id)['refund_id'])->toStartWith('re_fake_')
        ->and(refundAudits($id)[0]->actor_type)->toBe(ActorType::Guest);
});
