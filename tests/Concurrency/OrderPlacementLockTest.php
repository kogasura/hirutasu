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
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeGateway;
use Tests\Support\SecondConnection;
use Tests\TestCase;

// SchemaLockSmokeTest と同じ形（uses・afterEach）で片付ける（設計書 §16-4）。
uses(TestCase::class, DatabaseTruncation::class);

/*
| 注文の作成（OrderPlacement・M3 の計画 PR-8・A-1・A-5）のロックの順と、Stripe を呼んでいる間に tx を持たないこと。
| 既定の接続の tx の始まり・確定・戻しと、SQL と、決済画面を作る呼び出しを 1 列に並べて見る（RefreshDatabase の外側の tx を置かない）。
| 2 本目の接続で、お弁当の日の行を FOR SHARE で握る・休業日の行を確定せずに入れると、1 本目の作成が 1205（ロック待ちの切れ）で止まる。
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

    $begin = array_search('begin', $log, true);
    $first = array_search('commit', $log, true);
    $stripe = array_search('stripe.createCheckoutSession (tx 0)', $log, true);

    expect($begin)->toBeInt()->and($first)->toBeInt()->and($stripe)->toBeInt();

    // tx の前: 日の行は 1 文で作る（A-1）
    $before = array_slice($log, 0, (int) $begin);
    // tx1
    $tx1 = array_slice($log, (int) $begin + 1, (int) $first - (int) $begin - 1);
    // tx の外の Stripe の後: tx2
    $after = array_slice($log, (int) $stripe + 1);

    expect($before)->toContain('insert service_days on duplicate')
        ->and($before)->not->toContain('begin')
        ->and(array_slice($tx1, 0, 2))->toBe(['select service_days for update', 'select kitchen_closures for share'])
        ->and(array_values(array_filter($tx1, fn (string $entry): bool => str_starts_with($entry, 'insert'))))->toBe(['insert orders', 'insert order_lines'])
        ->and($stripe)->toBeGreaterThan($first)
        ->and($after)->toBe(['begin', 'update orders', 'commit']);
});

it('日の行が作り済みなら作る文を出さない。2 本目がその行を FOR SHARE で握る間、作成は tx1 の最初の FOR UPDATE で 1205 になり、注文を作らない', function (): void {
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

    expect(fn () => orderPlacementLockPost($seed))
        ->toThrow(function (QueryException $e): void {
            expect($e->getMessage())->toContain('1205 Lock wait timeout exceeded')
                ->and($e->getSql())->toContain('service_days')
                ->and(strtolower($e->getSql()))->toContain('for update');
        });

    $second->rollBack();

    // 作り済みの日を読んだ後に、作る文（INSERT … ON DUPLICATE KEY UPDATE）を 1 本も出していない
    expect(array_filter($sqls, fn (string $sql): bool => str_contains($sql, 'service_days')))->not->toBe([])
        ->and(array_filter($sqls, fn (string $sql): bool => str_contains($sql, 'on duplicate key update')))->toBe([])
        ->and(DB::table('orders')->count())->toBe(0)
        ->and(DB::table('service_days')->count())->toBe(1);
    $this->stripe->assertNothingCalled();
});

it('休業日にする tx が確定する前は、作成は休業日の行の FOR SHARE で待ち（1205）、注文を作らない', function (): void {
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

    // ロックを取らない読み（tx の前の受付中の見極め）は、確定前の休業日を見ずに通る。tx1 の FOR SHARE が待つ
    expect(fn () => orderPlacementLockPost($seed))
        ->toThrow(function (QueryException $e): void {
            expect($e->getMessage())->toContain('1205 Lock wait timeout exceeded')
                ->and($e->getSql())->toContain('kitchen_closures')
                ->and(strtolower($e->getSql()))->toContain('for share');
        });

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
