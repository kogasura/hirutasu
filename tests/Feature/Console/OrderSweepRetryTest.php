<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Support\Stripe\Dto\RefundResult;
use App\Support\Stripe\Exceptions\StripeTimedOut;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeStripeGateway;
use Tests\Support\SweepOrders;

uses(RefreshDatabase::class);

/*
| 返金と仮押さえの解除の拾い直し（hirutasu:order-sweep・設計書 §12-1・D-40・D-116・M3 の計画 PR-14）。期限切れの片付けは OrderSweepTest。
| 今の時刻は 2026-12-08 01:20（UTC）。拾い直しの対象（SweepOrders::refundDue）の最後の更新は 6 分前。
*/

beforeEach(function (): void {
    config(['hirutasu.alert_email' => 'alert@hirutasu.example.jp']);
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-08 01:20:00', 'UTC'));
    $this->stripe = FakeStripeGateway::install();
});

it('依頼し損ねた返金（取消から 5 分）を 1 回頼み直し、結果と監査を書く（CRON）', function (): void {
    $id = SweepOrders::refundDue(['payment_intent_id' => 'pi_test_sweep_retry']);
    $this->stripe->willReturn('createRefund', new RefundResult('re_test_sweep_retry', 'pending'));

    $this->artisan('hirutasu:order-sweep')
        ->expectsOutputToContain('返金と解除の頼み直し 1 件')
        ->assertSuccessful();

    expect($this->stripe->calls('createRefund'))->toBe([['orderId' => $id, 'paymentIntentId' => 'pi_test_sweep_retry']])
        ->and(SweepOrders::row($id))->toMatchArray(['status' => 'CANCELED', 'refund_status' => 'PENDING', 'refund_id' => 're_test_sweep_retry'])
        ->and(SweepOrders::audits($id))->toBe([
            ['order.refund_requested', ActorType::Cron, ['detail' => ['refundStatus' => 'PENDING']]],
        ]);
    Mail::assertNothingQueued();
});

it(':dataset の注文は拾い直さない（Stripe を呼ばず、アラートも出さない）', function (array $overrides): void {
    $id = SweepOrders::refundDue($overrides);
    $before = SweepOrders::row($id);

    $this->artisan('hirutasu:order-sweep')->assertSuccessful();

    $this->stripe->assertNothingCalled();
    expect(SweepOrders::row($id))->toBe($before)
        ->and(SweepOrders::audits($id))->toBe([]);
    Mail::assertNothingQueued();
})->with([
    'もう頼んである（refund_id あり）' => [['refund_id' => 're_test_asked']],
    '返金が済んだ（SUCCEEDED）' => [['refund_status' => 'SUCCEEDED', 'refund_id' => 're_test_done']],
    '支払いの ID が無い（頼めない・アラートは取消のときに出た）' => [['payment_intent_id' => null]],
    '今と違う Stripe のアカウントで払われた（頼めない・アラートは取消のときに出た）' => [['stripe_account_id' => 'acct_other_account']],
    'PAID（返金するのは取り消した注文だけ）' => [['status' => 'PAID', 'receipt_no' => 1, 'paid_at' => '2026-12-08 01:05:00.000000']],
]);

it('仮押さえの解除（RELEASING）も、最後の更新から 5 分で頼み直し、RELEASED にする（返金は頼まない）', function (): void {
    $id = SweepOrders::refundDue(['payment_intent_id' => 'pi_test_sweep_release', 'refund_status' => null, 'capture_status' => 'RELEASING']);
    $fresh = SweepOrders::refundDue(['refund_status' => null, 'capture_status' => 'RELEASING', 'updated_at' => '2026-12-08 01:15:00.000001']);
    $released = SweepOrders::refundDue(['refund_status' => null, 'capture_status' => 'RELEASED']);

    $this->artisan('hirutasu:order-sweep')
        ->expectsOutputToContain('返金と解除の頼み直し 1 件')
        ->assertSuccessful();

    expect($this->stripe->calls('releaseAuthorization'))->toBe([['orderId' => $id, 'paymentIntentId' => 'pi_test_sweep_release', 'attempt' => CarbonImmutable::parse('2026-12-08 01:14:00', 'UTC')->format('Uu')]])
        ->and(SweepOrders::row($id))->toMatchArray(['status' => 'CANCELED', 'capture_status' => 'RELEASED', 'refund_status' => null])
        ->and(SweepOrders::audits($id))->toBe([
            ['order.released', ActorType::Cron, ['detail' => ['captureStatus' => 'RELEASED']]],
        ])
        ->and(SweepOrders::row($fresh)['capture_status'])->toBe('RELEASING')
        ->and(SweepOrders::audits($released))->toBe([]);
    $this->stripe->assertNotCalled('createRefund');
});

it('頼み直しても通らなければ、返金待ちのまま列の後ろへ回し、5 分後にまた頼む', function (): void {
    $id = SweepOrders::refundDue();
    $this->stripe->willThrow('createRefund', new StripeTimedOut('Stripe から返事がありません。'));

    $this->artisan('hirutasu:order-sweep')->assertSuccessful();

    expect(SweepOrders::row($id))->toMatchArray([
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
    expect(SweepOrders::row($id)['refund_id'])->not->toBeNull();
});

it('解除が通らない間は、頼み直すたびに試行の印（冪等キー）を変える', function (): void {
    $id = SweepOrders::refundDue(['refund_status' => null, 'capture_status' => 'RELEASING']);
    $this->stripe
        ->willThrow('releaseAuthorization', new StripeTimedOut('Stripe から返事がありません。'))
        ->willThrow('releaseAuthorization', new StripeTimedOut('Stripe から返事がありません。'));

    for ($i = 0; $i < 3; $i++) {
        $this->artisan('hirutasu:order-sweep')->assertSuccessful();
        $this->travel(5)->minutes();
    }

    expect(array_unique(array_column($this->stripe->calls('releaseAuthorization'), 'attempt')))->toHaveCount(3)
        ->and(SweepOrders::row($id)['capture_status'])->toBe('RELEASED');
});
