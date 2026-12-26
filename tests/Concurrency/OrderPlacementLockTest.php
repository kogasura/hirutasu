<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use App\Support\Stripe\Dto\CheckoutSessionCreated;
use App\Support\Stripe\Dto\CheckoutSessionState;
use App\Support\Stripe\Dto\PaymentIntentState;
use App\Support\Stripe\Dto\RefundResult;
use App\Support\Stripe\Dto\WebhookEvent;
use App\Support\Stripe\StripeGateway;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeGateway;
use Tests\Support\SecondConnection;
use Tests\TestCase;

// SchemaLockSmokeTest と同じ形（uses・afterEach）で片付ける（設計書 §16-4）。
uses(TestCase::class, DatabaseTruncation::class);

/*
| 注文の作成（OrderPlacement・M3 の計画 PR-8・A-1・A-5）のロックの順と、Stripe を呼んでいる間に tx を持たないこと。
| 既定の接続の tx の始まり・確定・戻しと、SQL と、決済画面を作る呼び出しを 1 列に並べて見る（RefreshDatabase の外側の tx を置かない）。
| 2 本目の接続で、お弁当の日の行を FOR SHARE で握る・休業日の行を確定せずに入れると、1 本目の作成が 1205（ロック待ちの切れ）で止まり、
| やり直さずにメニューへ戻して理由を出す。1213（デッドロック）は 1 本の試験では起こせないので、tx1 の休業日の読みの後に投げて形を見る。
| 今は JST の 2026-12-02（水）10:28。12/3（木）のお弁当を頼む。
*/

/**
 * 掲載中の店・現場・QR・今効く売り手の版・品目を置く。
 *
 * @return array{token: string, kitchen: Kitchen, item: MenuItem}
 */
function orderPlacementLockSeed(): array
{
    $kitchen = Kitchen::factory()->create([
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create();
    $token = Tokens::generate();
    SiteQr::factory()->create([
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'token_hash' => app(Tokens::class)->hash($token),
    ]);
    Seller::factory()->create(['valid_from' => now()->subDay()]);

    return ['token' => $token, 'kitchen' => $kitchen, 'item' => MenuItem::factory()->create(['kitchen_id' => $kitchen->id])];
}

/**
 * その店の 12/3 のお弁当の日を作り、id を返す。接続を渡さなければ既定の接続で作る。
 */
function orderPlacementLockDay(Kitchen $kitchen, ?Connection $connection = null): int
{
    return ($connection ?? DB::connection())->table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => '2026-12-03',
        'cutoff_at' => '2026-12-02 03:00:00.000000',
        'created_at' => '2026-12-01 00:00:00.000000',
        'updated_at' => '2026-12-01 00:00:00.000000',
    ]);
}

/**
 * 「決済へ」を押す。
 *
 * @param  array{token: string, kitchen: Kitchen, item: MenuItem}  $seed
 */
function orderPlacementLockPost(array $seed): TestResponse
{
    return test()->post('/g/'.$seed['token'], [
        'service_date' => '2026-12-03',
        'qty' => [$seed['item']->id => '2'],
        'consent_version' => config()->string('hirutasu.consent.guest_notice_version'),
    ]);
}

/** ロックの取り合いで戻ったときの文（決済画面を作れなかったときと同じ） */
const ORDER_PLACEMENT_LOCK_BUSY = '決済の画面を開けませんでした。もう一度お試しください。お金は動いていません';

/**
 * 断ってメニュー（12/3 を選んだ画面）へ戻し、理由を出し、打った数だけを残したか（押し直せる断り）。
 *
 * @param  array{token: string, kitchen: Kitchen, item: MenuItem}  $seed
 */
function orderPlacementLockAssertBusy(TestResponse $response, array $seed): void
{
    $response->assertRedirect(route('public.guest.menu', ['token' => $seed['token'], 'date' => '2026-12-03']))
        ->assertSessionHas('orderRefused', ORDER_PLACEMENT_LOCK_BUSY);

    expect(session()->getOldInput())->toBe(['qty' => [$seed['item']->id => '2']]);
}

/**
 * tx1 の休業日の読み（FOR SHARE）の後に、MySQL のデッドロック（1213）を $times 回投げる（その tx が負けた形）。
 * 投げた回数を返す入れ物を渡す。
 */
function orderPlacementLockDeadlock(int $times, int &$thrown): void
{
    DB::listen(function (QueryExecuted $query) use ($times, &$thrown): void {
        $sql = strtolower($query->sql);

        if ($query->connectionName === SecondConnection::NAME || $thrown >= $times
            || ! str_contains($sql, 'kitchen_closures') || ! str_contains($sql, 'for share')) {
            return;
        }

        $thrown++;
        $pdo = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001);
        $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

        throw new QueryException((string) $query->connectionName, $query->sql, $query->bindings, $pdo);
    });
}

/**
 * 既定の接続の出来事（tx の始まり・確定・戻し・SQL）と、決済画面を作る呼び出し（そのときの tx の深さ）を、起きた順に $log へ書く。
 * SQL は頭の 1 語と、見る表とロックの印だけにする。
 *
 * @param  list<string>  $log
 */
function orderPlacementLockRecord(array &$log, FakeStripeGateway $fake): void
{
    Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$log): void {
        if ($event->connectionName !== SecondConnection::NAME) {
            $log[] = 'begin';
        }
    });
    Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$log): void {
        if ($event->connectionName !== SecondConnection::NAME) {
            $log[] = 'commit';
        }
    });
    Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) use (&$log): void {
        if ($event->connectionName !== SecondConnection::NAME) {
            $log[] = 'rollback';
        }
    });
    DB::listen(function (QueryExecuted $query) use (&$log): void {
        if ($query->connectionName === SecondConnection::NAME) {
            return;
        }

        $sql = strtolower($query->sql);
        preg_match('/\A\s*(\w+)/', $sql, $verb);
        preg_match('/(?:from|into|update)\s+`?(\w+)`?/', $sql, $table);
        $lock = match (true) {
            str_contains($sql, 'for update') => ' for update',
            str_contains($sql, 'for share') => ' for share',
            str_contains($sql, 'on duplicate key update') => ' on duplicate',
            default => '',
        };
        $log[] = ($verb[1] ?? '?').' '.($table[1] ?? '?').$lock;
    });

    $note = function (string $entry) use (&$log): void {
        $log[] = $entry;
    };

    app()->instance(StripeGateway::class, new readonly class($fake, $note) implements StripeGateway
    {
        /** @param  Closure(string): void  $note */
        public function __construct(private FakeStripeGateway $fake, private Closure $note) {}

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
            ($this->note)('stripe.createCheckoutSession (tx '.DB::transactionLevel().')');

            return $this->fake->createCheckoutSession($orderId, $lineItems, $metadata, $expiresAt, $successUrl, $cancelUrl);
        }

        public function expireCheckoutSession(string $sessionId): CheckoutSessionState
        {
            return $this->fake->expireCheckoutSession($sessionId);
        }

        public function retrieveCheckoutSession(string $sessionId): CheckoutSessionState
        {
            return $this->fake->retrieveCheckoutSession($sessionId);
        }

        public function createRefund(int $orderId, string $paymentIntentId): RefundResult
        {
            return $this->fake->createRefund($orderId, $paymentIntentId);
        }

        public function capturePayment(int $orderId, string $paymentIntentId, string $attempt): PaymentIntentState
        {
            return $this->fake->capturePayment($orderId, $paymentIntentId, $attempt);
        }

        public function releaseAuthorization(int $orderId, string $paymentIntentId, string $attempt): PaymentIntentState
        {
            return $this->fake->releaseAuthorization($orderId, $paymentIntentId, $attempt);
        }

        public function retrievePaymentIntent(string $paymentIntentId): PaymentIntentState
        {
            return $this->fake->retrievePaymentIntent($paymentIntentId);
        }

        public function constructWebhookEvent(string $payload, string $signatureHeader): WebhookEvent
        {
            return $this->fake->constructWebhookEvent($payload, $signatureHeader);
        }
    });
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 01:28:00', 'UTC'));
    $this->stripe = FakeStripeGateway::install();
});

afterEach(function (): void {
    SecondConnection::close();

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    $this->truncateTablesForAllConnections();
});

it('tx1 の最初の文はお弁当の日の行の FOR UPDATE、次に休業日の行の FOR SHARE。決済画面は tx の外で作り、tx2 で ID を書く', function (): void {
    $seed = orderPlacementLockSeed();
    $log = [];
    orderPlacementLockRecord($log, $this->stripe);

    orderPlacementLockPost($seed)->assertStatus(303);

    $begins = array_keys($log, 'begin', true);
    $commits = array_keys($log, 'commit', true);
    $stripe = array_search('stripe.createCheckoutSession (tx 0)', $log, true);

    expect($begins)->toHaveCount(3)->and($commits)->toHaveCount(3)->and($stripe)->toBeInt();

    // tx1 の前: 日の行は 1 文で作る（A-1）。締切の決まりは店の行を FOR SHARE で読み直す小さな tx の中（D-67・C-4）
    $tx0 = array_slice($log, $begins[0] + 1, $commits[0] - $begins[0] - 1);
    // tx1
    $tx1 = array_slice($log, $begins[1] + 1, $commits[1] - $begins[1] - 1);
    $first = $commits[1];
    // tx の外の Stripe の後: tx2
    $after = array_slice($log, (int) $stripe + 1);

    expect($tx0)->toBe(['select kitchens for share', 'insert service_days on duplicate'])
        ->and(array_slice($log, 0, $begins[0]))->not->toContain('insert service_days on duplicate')
        ->and(array_slice($tx1, 0, 2))->toBe(['select service_days for update', 'select kitchen_closures for share'])
        ->and(array_values(array_filter($tx1, fn (string $entry): bool => str_starts_with($entry, 'insert'))))->toBe(['insert orders', 'insert order_lines'])
        ->and($stripe)->toBeGreaterThan($first)
        ->and($after)->toBe(['begin', 'update orders', 'commit']);
});

it('日の行が作り済みなら作る文を出さない。2 本目がその行を FOR SHARE で握る間、作成は tx1 の最初の FOR UPDATE で 1205 になり、やり直さずに断り、注文を作らない', function (): void {
    $seed = orderPlacementLockSeed();
    $dayId = orderPlacementLockDay($seed['kitchen']);
    $second = SecondConnection::open();
    SecondConnection::shortenLockWait(DB::connection());
    $second->beginTransaction();
    expect($second->table('service_days')->where('id', $dayId)->sharedLock()->value('id'))->toBe($dayId);
    $this->withoutExceptionHandling();
    $sqls = [];
    DB::listen(function (QueryExecuted $query) use (&$sqls): void {
        if ($query->connectionName !== SecondConnection::NAME) {
            $sqls[] = strtolower($query->sql);
        }
    });

    $begins = 0;
    Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$begins): void {
        if ($event->connectionName !== SecondConnection::NAME) {
            $begins++;
        }
    });
    Log::spy();

    orderPlacementLockAssertBusy(orderPlacementLockPost($seed), $seed);

    $second->rollBack();

    // 作り済みの日を読んだ後に、作る文（INSERT … ON DUPLICATE KEY UPDATE）を 1 本も出していない。
    // 1205 はやり直さない（tx は 1 回だけ始めた。待ちが切れた文はログに出ないので tx の数で見る）
    expect(array_filter($sqls, fn (string $sql): bool => str_contains($sql, 'service_days')))->not->toBe([])
        ->and(array_filter($sqls, fn (string $sql): bool => str_contains($sql, 'on duplicate key update')))->toBe([])
        ->and($begins)->toBe(1)
        ->and(DB::table('orders')->count())->toBe(0)
        ->and(DB::table('service_days')->count())->toBe(1);
    $this->stripe->assertNothingCalled();
    Log::shouldHaveReceived('warning')->once()->with('ロックの取り合いで、注文を作れませんでした。', ['error_code' => 1205, 'attempts' => 1]);
});

it('休業日にする tx が確定する前は、作成は休業日の行の FOR SHARE で待ち（1205）、断って注文を作らない', function (): void {
    $seed = orderPlacementLockSeed();
    $second = SecondConnection::open();
    SecondConnection::shortenLockWait(DB::connection());
    $second->beginTransaction();
    $second->table('kitchen_closures')->insert([
        'kitchen_id' => $seed['kitchen']->id,
        'date' => '2026-12-03',
        'created_at' => '2026-12-02 01:28:00.000000',
    ]);
    $this->withoutExceptionHandling();

    $sqls = [];
    DB::listen(function (QueryExecuted $query) use (&$sqls): void {
        if ($query->connectionName !== SecondConnection::NAME) {
            $sqls[] = strtolower($query->sql);
        }
    });

    // ロックを取らない読み（tx の前の受付中の見極め）は、確定前の休業日を見ずに通る。tx1 の FOR SHARE が待ち、1205 で断る
    orderPlacementLockAssertBusy(orderPlacementLockPost($seed), $seed);

    $second->rollBack();

    // FOR SHARE を出した後（待ちが切れた文はログに出ない）、やり直していない（FOR UPDATE は 1 回）
    expect(array_values(array_filter($sqls, fn (string $sql): bool => str_contains($sql, 'service_days') && str_contains($sql, 'for update'))))->toHaveCount(1);

    expect(DB::table('orders')->count())->toBe(0);
    $this->stripe->assertNothingCalled();
});

it('臨時営業の行を消して休みに戻す tx が確定する前は、作成は例外の行の FOR SHARE で待ち（1205）、断って注文を作らない（D-63）', function (): void {
    $seed = orderPlacementLockSeed();
    // 毎週は営業しない店が、12/3 だけ臨時営業にしている
    $seed['kitchen']->forceFill(['business_weekdays' => 0])->save();
    DB::table('kitchen_closures')->insert([
        'kitchen_id' => $seed['kitchen']->id,
        'date' => '2026-12-03',
        'is_open' => true,
        'created_at' => '2026-12-01 00:00:00.000000',
    ]);
    $second = SecondConnection::open();
    SecondConnection::shortenLockWait(DB::connection());
    $second->beginTransaction();
    expect($second->table('kitchen_closures')->where('kitchen_id', $seed['kitchen']->id)->delete())->toBe(1);
    $this->withoutExceptionHandling();

    // ロックを取らない読み（tx の前の見極め）は、確定前の削除を見ずに臨時営業として通る。tx1 の FOR SHARE が待ち、1205 で断る
    orderPlacementLockAssertBusy(orderPlacementLockPost($seed), $seed);

    $second->rollBack();

    expect(DB::table('orders')->count())->toBe(0);
    $this->stripe->assertNothingCalled();
});

it('tx の前の見極めの後に、2 本目が同じ日の行を先に作って確定しても、作る文は落ちず、行は 1 つでその行に入れる', function (): void {
    $seed = orderPlacementLockSeed();
    $second = SecondConnection::open();
    $done = false;

    // 受付中の見極めで作り済みの日を読んだ直後（作る文の前）に、2 本目が同じ日の行を作る
    DB::listen(function (QueryExecuted $query) use ($second, $seed, &$done): void {
        if ($done || $query->connectionName === SecondConnection::NAME
            || ! str_contains($query->sql, 'service_days') || ! str_starts_with(strtolower($query->sql), 'select')) {
            return;
        }

        $done = true;
        orderPlacementLockDay($seed['kitchen'], $second);
    });

    orderPlacementLockPost($seed)->assertStatus(303);

    $day = DB::table('service_days')->where('kitchen_id', $seed['kitchen']->id)->sole();

    expect($done)->toBeTrue()
        ->and(DB::table('orders')->where('service_day_id', $day->id)->count())->toBe(1)
        // 先に作られた行が正（作る文は何も書き換えない）
        ->and($day->created_at)->toBe('2026-12-01 00:00:00.000000');
});

it('tx1 が 1 回デッドロック（1213）で戻ったら、tx1 をもう 1 回だけやり直して注文を作り、決済画面へ移す', function (): void {
    $seed = orderPlacementLockSeed();
    $thrown = 0;
    orderPlacementLockDeadlock(1, $thrown);
    $log = [];
    orderPlacementLockRecord($log, $this->stripe);

    orderPlacementLockPost($seed)->assertStatus(303);

    $order = DB::table('orders')->sole();

    expect($thrown)->toBe(1)
        // 頭の 1 本は日の行を作る小さな tx（D-67）。tx1 の 1 回目は戻し、2 回目は最初の文から確定まで。決済画面は確定の後に 1 回
        ->and(array_values(array_filter($log, fn (string $entry): bool => in_array($entry, ['begin', 'commit', 'rollback'], true) || str_starts_with($entry, 'stripe.'))))
        ->toBe(['begin', 'commit', 'begin', 'rollback', 'begin', 'commit', 'stripe.createCheckoutSession (tx 0)', 'begin', 'commit'])
        ->and(array_values(array_filter($log, fn (string $entry): bool => $entry === 'select service_days for update')))->toHaveCount(2)
        ->and(DB::table('order_lines')->where('order_id', $order->id)->count())->toBe(1)
        ->and($this->stripe->calls('createCheckoutSession'))->toHaveCount(1)
        ->and($this->stripe->calls('createCheckoutSession')[0]['orderId'] ?? null)->toBe($order->id);
});

it('やり直しの tx1 もデッドロック（1213）で戻ったら、メニューへ戻して理由を出し、注文を残さず Stripe を呼ばない', function (): void {
    $seed = orderPlacementLockSeed();
    $thrown = 0;
    orderPlacementLockDeadlock(2, $thrown);
    Log::spy();

    orderPlacementLockAssertBusy(orderPlacementLockPost($seed), $seed);

    expect($thrown)->toBe(2)
        ->and(DB::table('orders')->count())->toBe(0)
        ->and(DB::table('order_lines')->count())->toBe(0);
    $this->stripe->assertNothingCalled();
    Log::shouldHaveReceived('warning')->once()->with('ロックの取り合いで、注文を作れませんでした。', ['error_code' => 1213, 'attempts' => 2]);
});
