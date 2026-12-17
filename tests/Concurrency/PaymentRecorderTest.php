<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeGateway;
use Tests\Support\SecondConnection;
use Tests\TestCase;

// SchemaLockSmokeTest と同じ形（uses・afterEach）で片付ける（設計書 §16-4）。
uses(TestCase::class, DatabaseTruncation::class);

/*
| 支払いが届いたときのロックの順（設計書 §12-1・M3 の計画 A-5・PR-11a）。Webhook（POST /stripe/webhook）で確かめる。
| PAID の tx は、お弁当の日の行を FOR UPDATE してから受取番号（max+1）を読む。
| 2 本目がその日の行を FOR SHARE で握る間、Webhook は 1205 で止まり（500 を返し、Stripe が送り直す）、注文を書かない。
| 受取番号の通し（D-80）は日をまたぐので、現場 × 店の組の行も FOR UPDATE で握る。2 本目がその行を握る間も同じく 1205 で止まる。
| 2 本目が同じ日の別の注文を先に PAID にして確定したら、Webhook はその後の番号を振る（1 から欠けず、重ならない）。
*/

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-08 01:05:00', 'UTC'));
    FakeStripeGateway::install();
    $this->kitchen = Kitchen::factory()->create();
    $this->site = Site::factory()->create();
    SiteQr::factory()->create(['site_id' => $this->site->id, 'kitchen_id' => $this->kitchen->id]);
    $this->sellerId = Seller::factory()->create()->id;

    $day = fn (string $date): int => DB::table('service_days')->insertGetId([
        'kitchen_id' => $this->kitchen->id,
        'service_date' => $date,
        'cutoff_at' => '2026-12-09 03:00:00.000000',
        'created_at' => '2026-12-06 00:00:00.000000',
        'updated_at' => '2026-12-06 00:00:00.000000',
    ]);
    $this->day = $day('2026-12-10');
    $this->otherDay = $day('2026-12-11');
});

afterEach(function (): void {
    SecondConnection::close();

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    $this->truncateTablesForAllConnections();
});

/**
 * その日の PENDING の注文を足し、id を返す。
 */
function paymentRecorderOrder(int $dayId): int
{
    $test = test();

    return DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $test->site->id,
        'kitchen_id' => $test->kitchen->id,
        'status' => 'PENDING',
        'hold_expires_at' => '2026-12-08 01:10:00.000000',
        'livemode' => false,
        'amount' => 1300,
        'site_name_snapshot' => $test->site->name,
        'site_prefecture_snapshot' => $test->site->prefecture,
        'site_address_snapshot' => $test->site->address,
        'seller_id' => $test->sellerId,
        'stripe_account_id' => 'acct_fake_for_tests',
        'access_token_hash' => hash('sha256', Str::random(16)),
        'notice_consent_version' => '2026-12-01',
        'created_at' => '2026-12-08 01:00:00.000000',
        'updated_at' => '2026-12-08 01:00:00.000000',
    ]);
}

/**
 * 注文 $orderId の支払いが済んだ通知を、正しい署名で送る。
 */
function paymentRecorderSend(int $orderId): TestResponse
{
    $payload = (string) json_encode([
        'id' => 'evt_test_'.$orderId,
        'object' => 'event',
        'type' => 'checkout.session.completed',
        'livemode' => false,
        'data' => ['object' => [
            'id' => 'cs_test_'.$orderId,
            'object' => 'checkout.session',
            'status' => 'complete',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_test_'.$orderId,
            'amount_total' => 1300,
            'currency' => 'jpy',
            'client_reference_id' => (string) $orderId,
            'metadata' => ['app' => 'hirutasu', 'env' => 'testing', 'order_id' => (string) $orderId],
        ]],
    ]);

    return test()->call('POST', '/stripe/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => FakeStripeGateway::signatureFor($payload),
    ], $payload);
}

/**
 * 2 本目でお弁当の日の行を FOR SHARE で握り、1 本目の待ちを短くする。
 */
function paymentRecorderHold(int $dayId): Connection
{
    $second = SecondConnection::open();
    SecondConnection::shortenLockWait(DB::connection());
    $second->beginTransaction();
    expect($second->table('service_days')->where('id', $dayId)->sharedLock()->value('id'))->toBe($dayId);

    return $second;
}

it('2 本目がその日のお弁当の日の行を FOR SHARE で握る間、Webhook は 1205 で 500 を返して注文を書かず、離した後の再送で PAID になる', function (): void {
    $id = paymentRecorderOrder($this->day);
    $second = paymentRecorderHold($this->day);

    // 500 なので Stripe が送り直す
    $response = paymentRecorderSend($id)->assertStatus(500);

    expect($response->exception)->toBeInstanceOf(QueryException::class)
        ->and($response->exception?->getMessage())->toContain('1205 Lock wait timeout exceeded')
        ->and(DB::table('orders')->where('id', $id)->first(['status', 'receipt_no', 'payment_intent_id']))
        ->toEqual((object) ['status' => 'PENDING', 'receipt_no' => null, 'payment_intent_id' => null])
        ->and(DB::table('audit_logs')->count())->toBe(0);

    $second->rollBack();
    paymentRecorderSend($id)->assertOk();

    expect(DB::table('orders')->where('id', $id)->first(['status', 'receipt_no']))
        ->toEqual((object) ['status' => 'PAID', 'receipt_no' => 1]);
});

it('2 本目が現場 × 店の組の行を FOR SHARE で握る間、Webhook は 1205 で 500 を返して注文を書かない', function (): void {
    $id = paymentRecorderOrder($this->day);
    $second = SecondConnection::open();
    SecondConnection::shortenLockWait(DB::connection());
    $second->beginTransaction();
    expect($second->table('site_qrs')->where('site_id', $this->site->id)->sharedLock()->count())->toBe(1);

    $response = paymentRecorderSend($id)->assertStatus(500);

    expect($response->exception?->getMessage())->toContain('1205 Lock wait timeout exceeded')
        ->and(DB::table('orders')->where('id', $id)->value('status'))->toBe('PENDING');
});

it('2 本目が別の日の行を握っていても、Webhook は通る', function (): void {
    $id = paymentRecorderOrder($this->day);
    paymentRecorderHold($this->otherDay);

    paymentRecorderSend($id)->assertOk();

    expect(DB::table('orders')->where('id', $id)->value('status'))->toBe('PAID');
});

it('tx の外で注文を引いた後に、2 本目が同じ日の別の注文を PAID にして確定しても、番号は 1 から欠けず重ならない', function (): void {
    $first = paymentRecorderOrder($this->day);
    $other = paymentRecorderOrder($this->day);
    $second = SecondConnection::open();
    $done = false;

    // 1 本目が tx の外で注文を引いた直後（日の行を握る前）に、2 本目が同じ順（日の行 → 番号）で別の注文を PAID にする
    DB::listen(function (QueryExecuted $query) use ($second, $other, &$done): void {
        if ($done || $query->connectionName === SecondConnection::NAME
            || ! str_contains($query->sql, 'from `orders`') || str_contains($query->sql, 'for update')) {
            return;
        }

        $done = true;
        $second->transaction(function () use ($second, $other): void {
            $second->table('service_days')->where('id', test()->day)->lockForUpdate()->value('id');
            $next = (int) $second->table('orders')->where('service_day_id', test()->day)->max('receipt_no') + 1;
            $second->table('orders')->where('id', $other)->update([
                'status' => 'PAID',
                'receipt_no' => $next,
                'paid_at' => '2026-12-08 01:05:00.000000',
                'payment_intent_id' => 'pi_test_second',
            ]);
        });
    });

    paymentRecorderSend($first)->assertOk();

    expect($done)->toBeTrue()
        ->and(DB::table('orders')->where('service_day_id', $this->day)->orderBy('receipt_no')->pluck('receipt_no', 'id')->all())
        ->toBe([$other => 1, $first => 2]);
});
