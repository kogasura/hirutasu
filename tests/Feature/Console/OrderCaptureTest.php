<?php

declare(strict_types=1);

// 助けの関数を、このファイルだけの名前空間に置く（Pest は全部の試験のファイルを 1 つのプロセスで読む）。

namespace Tests\Feature\Console\OrderCaptureTest;

use App\Domain\Audit\ActorType;
use App\Mail\AlertMail;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Stripe\Dto\PaymentIntentState;
use App\Support\Stripe\Exceptions\StripeIdempotencyConflict;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\Exceptions\StripeTimedOut;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\FakeStripeGateway;
use Throwable;

uses(RefreshDatabase::class);

/*
| 締めた日の注文の代金の確定（D-116）。hirutasu:capture を artisan で回す。Stripe は FakeStripeGateway。
| 注文の行は DB に直に足す。今の時刻は 2026-12-09 03:01（UTC）、締切は 03:00。
*/

/**
 * 仮押さえ中の PAID の注文を足す（店・現場・QR・売り手・お弁当の日も作る）。id を返す。
 *
 * @param  array<string, mixed>  $overrides  注文の列
 */
function authorizedOrder(array $overrides = [], string $dayStatus = 'CLOSED'): int
{
    $kitchen = Kitchen::factory()->create();
    $site = Site::factory()->create();
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);

    $dayId = DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => '2026-12-10',
        'cutoff_at' => '2026-12-09 03:00:00.000000',
        'status' => $dayStatus,
        'created_at' => '2026-12-06 00:00:00.000000',
        'updated_at' => '2026-12-06 00:00:00.000000',
    ]);

    return DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => 'PAID',
        'hold_expires_at' => '2026-12-08 01:10:00.000000',
        'checkout_session_id' => 'cs_test_'.Str::random(12),
        'livemode' => false,
        'payment_intent_id' => 'pi_test_'.Str::random(12),
        'capture_status' => 'AUTHORIZED',
        'receipt_no' => 1,
        'paid_at' => '2026-12-08 01:05:00.000000',
        'amount' => 1300,
        'site_name_snapshot' => $site->name,
        'site_prefecture_snapshot' => $site->prefecture,
        'site_address_snapshot' => $site->address,
        'seller_id' => Seller::factory()->create()->id,
        'stripe_account_id' => 'acct_fake_for_tests',
        'access_token_hash' => hash('sha256', Str::random(16)),
        'notice_consent_version' => '2026-12-01',
        'created_at' => '2026-12-08 01:00:00.000000',
        'updated_at' => '2026-12-08 01:05:00.000000',
        ...$overrides,
    ]);
}

/**
 * @return array<string, mixed>
 */
function captureRow(int $id): array
{
    return (array) DB::table('orders')->where('id', $id)->first();
}

/**
 * 注文の監査の行の [action, actor_type, metadata]（古い順）。
 *
 * @return list<array{0: string, 1: ActorType, 2: array<string, mixed>}>
 */
function captureAudits(int $id): array
{
    /** @var list<array{0: string, 1: ActorType, 2: array<string, mixed>}> */
    return array_values(AuditLog::query()->where('target_type', 'order')->where('target_id', (string) $id)->orderBy('id')->get()
        ->map(static fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->metadata])->all());
}

beforeEach(function (): void {
    config(['hirutasu.alert_email' => 'alert@hirutasu.example.jp']);
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-09 03:01:00', 'UTC'));
    $this->stripe = FakeStripeGateway::install();
});

it('締めた日の仮押さえを 1 回だけ確定し、CAPTURED と監査を書く。2 回目は Stripe を呼ばない', function (string $dayStatus): void {
    $id = authorizedOrder(['payment_intent_id' => 'pi_test_capture'], $dayStatus);

    $this->artisan('hirutasu:capture')->expectsOutputToContain('確定 1 件')->assertSuccessful();
    $this->travel(1)->minutes();
    $this->artisan('hirutasu:capture')->expectsOutputToContain('確定 0 件')->assertSuccessful();

    expect($this->stripe->calls('capturePayment'))->toBe([['orderId' => $id, 'paymentIntentId' => 'pi_test_capture', 'attempt' => CarbonImmutable::parse('2026-12-08 01:05:00', 'UTC')->format('Uu')]])
        ->and(captureRow($id))->toMatchArray([
            'status' => 'PAID',
            'capture_status' => 'CAPTURED',
            'captured_at' => '2026-12-09 03:01:00.000000',
            'paid_at' => '2026-12-08 01:05:00.000000',
        ])
        ->and(captureAudits($id))->toBe([['order.captured', ActorType::Cron, ['detail' => ['captureStatus' => 'CAPTURED']]]]);
    Mail::assertNothingQueued();
})->with(['CLOSED', 'DISPATCHED']);

it('確定しない注文は Stripe を呼ばず、行も変えない', function (array $overrides, string $dayStatus): void {
    $id = authorizedOrder($overrides, $dayStatus);
    $before = captureRow($id);

    $this->artisan('hirutasu:capture')->assertSuccessful();

    $this->stripe->assertNothingCalled();
    expect(captureRow($id))->toBe($before);
    Mail::assertNothingQueued();
})->with([
    '日がまだ OPEN' => [[], 'OPEN'],
    '決済の ID が無い見本（確定済み）' => [['payment_intent_id' => null, 'capture_status' => 'CAPTURED', 'captured_at' => '2026-12-08 01:05:00.000000'], 'CLOSED'],
    '取り消して解除を待つ' => [['status' => 'CANCELED', 'capture_status' => 'RELEASING'], 'CLOSED'],
]);

it('別の Stripe のアカウントの注文は頼まず、アラートを 1 通だけ出す。今のアカウントの注文は確定する', function (): void {
    $other = authorizedOrder(['stripe_account_id' => 'acct_other_account']);
    $mine = authorizedOrder();

    $this->artisan('hirutasu:capture')->assertSuccessful();
    $this->travel(1)->minutes();
    $this->artisan('hirutasu:capture')->assertSuccessful();

    expect(array_column($this->stripe->calls('capturePayment'), 'orderId'))->toBe([$mine])
        ->and(captureRow($other)['capture_status'])->toBe('AUTHORIZED');
    Mail::assertQueued(AlertMail::class, 1);
    Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => str_contains($mail->alertBody, "注文 {$other}\n"));
});

it('断られて仮押さえが解けていれば CAPTURE_FAILED にし、アラートを 1 通出す。注文は PAID のまま', function (): void {
    $id = authorizedOrder(['payment_intent_id' => 'pi_test_gone']);
    $this->stripe->willThrow('capturePayment', new StripeRequestFailed('断られました。', 400))
        ->willReturn('retrievePaymentIntent', new PaymentIntentState('pi_test_gone', 'canceled'));

    $this->artisan('hirutasu:capture')->expectsOutputToContain('確定できず 1 件')->assertSuccessful();
    $this->artisan('hirutasu:capture')->assertSuccessful();

    $this->stripe->assertCalled('capturePayment', 1);
    expect(captureRow($id))->toMatchArray(['status' => 'PAID', 'capture_status' => 'CAPTURE_FAILED', 'captured_at' => null])
        ->and(captureAudits($id))->toBe([['order.capture_failed', ActorType::Cron, ['detail' => ['captureStatus' => 'CAPTURE_FAILED']]]]);
    Mail::assertQueued(AlertMail::class, 1);
    Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => str_contains($mail->alertSubject, "注文 {$id}")
        && ! str_contains($mail->alertBody, 'pi_test_gone'));
});

it('断られても確定済みなら CAPTURED にする', function (): void {
    $id = authorizedOrder(['payment_intent_id' => 'pi_test_done']);
    $this->stripe->willThrow('capturePayment', new StripeRequestFailed('断られました。', 400))
        ->willReturn('retrievePaymentIntent', new PaymentIntentState('pi_test_done', 'succeeded'));

    $this->artisan('hirutasu:capture')->expectsOutputToContain('確定 1 件')->assertSuccessful();

    expect(captureRow($id))->toMatchArray(['capture_status' => 'CAPTURED', 'captured_at' => '2026-12-09 03:01:00.000000']);
    Mail::assertNothingQueued();
});

it('確定できたか分からなければ AUTHORIZED のまま列の後ろへ回し、次の回に別の試行の印でまた頼む', function (Throwable $error, int $retrieved): void {
    $id = authorizedOrder();
    $this->stripe->willThrow('capturePayment', $error);

    $this->artisan('hirutasu:capture')->expectsOutputToContain('次の回へ 1 件')->assertSuccessful();

    $this->stripe->assertCalled('retrievePaymentIntent', $retrieved);
    expect(captureRow($id))->toMatchArray(['capture_status' => 'AUTHORIZED', 'captured_at' => null, 'updated_at' => '2026-12-09 03:01:00.000000'])
        ->and(captureAudits($id))->toBe([]);
    Mail::assertNothingQueued();

    $this->travel(1)->minutes();
    $this->artisan('hirutasu:capture')->expectsOutputToContain('確定 1 件')->assertSuccessful();
    expect(captureRow($id)['capture_status'])->toBe('CAPTURED')
        ->and(array_unique(array_column($this->stripe->calls('capturePayment'), 'attempt')))->toHaveCount(2);
})->with([
    '打ち切り' => [fn (): Throwable => new StripeTimedOut('返事がありません。'), 0],
    '409' => [fn (): Throwable => new StripeIdempotencyConflict('処理中です。'), 0],
    '断られたが、まだ仮押さえ中' => [fn (): Throwable => new StripeRequestFailed('断られました。', 400), 1],
]);

it('1 件目の返事が来なくても、2 件目は確定する。1 件目は AUTHORIZED のまま', function (): void {
    $first = authorizedOrder();
    $second = authorizedOrder();
    $this->stripe->willThrow('capturePayment', new StripeTimedOut('返事がありません。'));

    $this->artisan('hirutasu:capture')->assertSuccessful();

    expect(array_column($this->stripe->calls('capturePayment'), 'orderId'))->toBe([$first, $second])
        ->and(captureRow($first)['capture_status'])->toBe('AUTHORIZED')
        ->and(captureRow($second)['capture_status'])->toBe('CAPTURED');
});

it('Stripe の鍵がそろっていない間は確定を頼まない。締切から 30 分を過ぎても確定を待つ注文があれば、アラートを 1 日 1 通だけ出す。日が OPEN の注文は入れない', function (): void {
    $stripe = FakeStripeGateway::install(configured: false);
    $stuck = [authorizedOrder(), authorizedOrder(dayStatus: 'DISPATCHED')];
    authorizedOrder(dayStatus: 'OPEN');

    $this->travelTo(CarbonImmutable::parse('2026-12-09 03:30:00', 'UTC'));
    $this->artisan('hirutasu:capture')->assertSuccessful();
    Mail::assertNothingQueued();

    $this->travel(1)->minutes();
    $this->artisan('hirutasu:capture')->assertSuccessful();
    $this->travel(1)->minutes();
    $this->artisan('hirutasu:capture')->assertSuccessful();

    $stripe->assertNothingCalled();
    expect(captureRow($stuck[0])['capture_status'])->toBe('AUTHORIZED');
    Mail::assertQueued(AlertMail::class, 1);
    Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->alertSubject === '代金の確定が終わっていない注文があります'
        && str_contains($mail->alertBody, '注文 '.implode('・', $stuck)."\n"));
});

it('締切から 30 分を過ぎていても、その回で確定できた注文は知らせない', function (): void {
    $id = authorizedOrder();
    $this->travelTo(CarbonImmutable::parse('2026-12-09 04:00:00', 'UTC'));

    $this->artisan('hirutasu:capture')->expectsOutputToContain('確定 1 件')->assertSuccessful();

    expect(captureRow($id)['capture_status'])->toBe('CAPTURED');
    Mail::assertNothingQueued();
});
