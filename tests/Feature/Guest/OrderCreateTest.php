<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Menu\TaxCategory;
use App\Domain\Order\OrderStatus;
use App\Models\AuditLog;
use App\Models\DailyMenu;
use App\Models\Kitchen;
use App\Models\KitchenClosure;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Scopes\KitchenScope;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\Exceptions\StripeTimedOut;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeGateway;

uses(RefreshDatabase::class);

/*
| 注文者の注文の作成（G-2・POST /g/{token}・設計書 §6-3・§6-5・§12-1・M3 の計画 PR-8）を HTTP で確かめる。ログインしない。
| Stripe は FakeStripeGateway に替え、決済画面を作る呼び出しの引数を assert する。
| 時刻は 2026-12-02（水）10:28（JST）に止める（見本の場面）。受付中の日は 12/3・12/4・12/7・12/8・12/9。
| ロックの順と、Stripe を呼んでいる間に tx を持たないことは tests/Concurrency/OrderPlacementLockTest.php で見る。
| 入力の誤りとメニューの画面の「決済へ」は OrderCreateInputTest.php で見る。
*/

/** 見本の場面の今（JST の 2026-12-02 10:28） */
const ORDER_CREATE_NOW = '2026-12-02 01:28:00';

/**
 * 今の承諾の文の版（画面が送る値）。
 */
function orderCreateConsent(): string
{
    return config()->string('hirutasu.consent.guest_notice_version');
}

/**
 * 掲載中の店・現場・QR・今効く売り手の版を置き、QR のトークンを返す。
 *
 * @return array{token: string, site: Site, kitchen: Kitchen, seller: Seller}
 */
function orderCreateSeed(int $markup = 0, string $kitchenName = 'おんたけ弁当'): array
{
    $kitchen = Kitchen::factory()->create([
        'name' => $kitchenName,
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create(['name' => '福島 庁舎改修現場', 'prefecture' => 7, 'address' => '福島市杉妻町 2-16', 'markup' => $markup]);
    $token = Tokens::generate();
    SiteQr::factory()->create([
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'token_hash' => app(Tokens::class)->hash($token),
    ]);
    $seller = Seller::query()->first() ?? Seller::factory()->create(['trade_name' => '昼タス', 'valid_from' => now()->subDay()]);

    return ['token' => $token, 'site' => $site, 'kitchen' => $kitchen, 'seller' => $seller];
}

/**
 * 店の品目を 1 つ作る。
 *
 * @param  array<string, mixed>  $attributes
 */
function orderCreateItem(Kitchen $kitchen, array $attributes = []): MenuItem
{
    return MenuItem::factory()->create(['kitchen_id' => $kitchen->id, ...$attributes]);
}

/**
 * 作り済みのお弁当の日を DB に直に足し、id を返す。
 */
function orderCreateServiceDay(Kitchen $kitchen, string $date, string $cutoffUtc, string $status = 'OPEN'): int
{
    return DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => $date,
        'status' => $status,
        'cutoff_at' => $cutoffUtc.'.000000',
        'created_at' => '2026-12-01 00:00:00.000000',
        'updated_at' => '2026-12-01 00:00:00.000000',
    ]);
}

/**
 * 送る中身（日付・品目の数・承諾の版）。
 *
 * @param  array<int|string, mixed>  $qty
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function orderCreateData(array $qty, string $date = '2026-12-03', array $extra = []): array
{
    return ['service_date' => $date, 'qty' => $qty, 'consent_version' => orderCreateConsent(), ...$extra];
}

/**
 * メニュー（その日を選んだ画面）から「決済へ」を押す。
 *
 * @param  array<string, mixed>  $data
 */
function orderCreatePost(string $token, array $data, string $from = '?date=2026-12-03'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->from('/g/'.$token.$from)
        ->post('/g/'.$token, $data);
}

/**
 * その店の注文の数とお弁当の日の行の数。
 *
 * @return array{orders: int, days: int}
 */
function orderCreateCounts(Kitchen $kitchen): array
{
    return [
        'orders' => DB::table('orders')->where('kitchen_id', $kitchen->id)->count(),
        'days' => DB::table('service_days')->where('kitchen_id', $kitchen->id)->count(),
    ];
}

function orderCreateOnly(): Order
{
    return Order::query()->withoutGlobalScope(KitchenScope::class)->sole();
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(ORDER_CREATE_NOW, 'UTC'));
    $this->stripe = FakeStripeGateway::install();
});

describe('作る', function (): void {
    it('QR の店の受付中の日に、お弁当の日の行・PENDING の注文・明細を作り、決済画面を作って 303 で移す', function (): void {
        $seed = orderCreateSeed(markup: 50);
        $karaage = orderCreateItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'unit_price' => 650, 'sort_order' => 1]);
        $tea = orderCreateItem($seed['kitchen'], ['name' => 'お茶', 'unit_price' => 150, 'tax_category' => TaxCategory::Standard, 'sort_order' => 2]);
        $sake = orderCreateItem($seed['kitchen'], ['name' => '焼き鮭弁当', 'unit_price' => 700, 'sort_order' => 0]);

        $response = orderCreatePost($seed['token'], orderCreateData([$karaage->id => '2', $tea->id => '1', $sake->id => '0']));

        $order = orderCreateOnly();
        $day = DB::table('service_days')->where('kitchen_id', $seed['kitchen']->id)->sole();

        $response->assertStatus(303)->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_fake_1');

        // お弁当の日の行は締切（前日 12:00 JST）を焼き込んで作る
        expect($day->service_date)->toBe('2026-12-03')
            ->and($day->status)->toBe('OPEN')
            ->and($day->cutoff_at)->toBe('2026-12-02 03:00:00.000000');

        expect($order->service_day_id)->toBe($day->id)
            ->and($order->kitchen_id)->toBe($seed['kitchen']->id)
            ->and($order->site_id)->toBe($seed['site']->id)
            ->and($order->status)->toBe(OrderStatus::Pending)
            ->and($order->hold_expires_at->format('Y-m-d H:i:s'))->toBe('2026-12-02 01:38:00')
            ->and($order->checkout_session_id)->toBe('cs_test_fake_1')
            ->and($order->livemode)->toBeFalse()
            ->and($order->payment_intent_id)->toBeNull()
            ->and($order->receipt_no)->toBeNull()
            ->and($order->paid_at)->toBeNull()
            ->and($order->refund_status)->toBeNull()
            ->and($order->amount)->toBe((650 + 50) * 2 + (150 + 50))
            ->and($order->site_name_snapshot)->toBe('福島 庁舎改修現場')
            ->and($order->site_prefecture_snapshot)->toBe(7)
            ->and($order->site_address_snapshot)->toBe('福島市杉妻町 2-16')
            ->and($order->seller_id)->toBe($seed['seller']->id)
            ->and($order->stripe_account_id)->toBe('acct_fake_for_tests')
            ->and($order->notice_consent_version)->toBe(orderCreateConsent());

        // 明細は品目の並び順。品名・店の価格・売値（＋加算額）・区分・率を写す。数 0 の品目は入れない
        $lines = OrderLine::query()->where('order_id', $order->id)->orderBy('id')->get()
            ->map(fn (OrderLine $line): array => [$line->menu_item_id, $line->name, $line->unit_price, $line->sale_price, $line->tax_category, $line->tax_rate, $line->quantity])
            ->all();

        expect($lines)->toBe([
            [$karaage->id, '唐揚げ弁当', 650, 700, TaxCategory::Reduced, 8, 2],
            [$tea->id, 'お茶', 150, 200, TaxCategory::Standard, 10, 1],
        ]);

        $this->stripe->assertCalled('createCheckoutSession');
        $call = $this->stripe->calls('createCheckoutSession')[0];
        $successUrl = $call['successUrl'];
        assert(is_string($successUrl));
        $accessToken = substr($successUrl, strlen(url('/g/order').'/'));

        expect($call['orderId'])->toBe($order->id)
            ->and($call['lineItems'])->toBe([
                ['name' => '唐揚げ弁当', 'unit_amount' => 700, 'quantity' => 2],
                ['name' => 'お茶', 'unit_amount' => 200, 'quantity' => 1],
            ])
            ->and($call['metadata'])->toBe([
                'kitchen_id' => (string) $seed['kitchen']->id,
                'site_id' => (string) $seed['site']->id,
                'service_date' => '2026-12-03',
            ])
            // Stripe の期限は注文の期限＋21 分（D-40）
            ->and($call['expiresAt'])->toBeInstanceOf(DateTimeInterface::class)
            ->and(CarbonImmutable::instance($call['expiresAt'])->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-02 01:59:00')
            ->and($successUrl)->toStartWith(url('/g/order').'/')
            ->and($accessToken)->toMatch('/\A[A-Za-z0-9_-]{32}\z/')
            ->and(app(Tokens::class)->hash($accessToken))->toBe($order->access_token_hash)
            // 取りやめはメニュー（その日を選んだ形）
            ->and($call['cancelUrl'])->toBe(url('/g/'.$seed['token']).'?date=2026-12-03');

        $this->stripe->assertNotCalled('expireCheckoutSession');
        $this->stripe->assertNotCalled('createRefund');

        // 戻り先の完了画面は、その注文を開く
        $this->get('/g/order/'.$accessToken)->assertOk()->assertSee('唐揚げ弁当');
    });

    it('鍵が live なら livemode=true の注文にする', function (): void {
        $this->stripe = FakeStripeGateway::install(live: true);
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);

        orderCreatePost($seed['token'], orderCreateData([$item->id => '1']))->assertStatus(303);

        expect(orderCreateOnly()->livemode)->toBeTrue();
    });

    it('作り済みのお弁当の日は、行を作らずにその行に入れる（行の締切が正）', function (): void {
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);
        // 行に焼き込んだ締切（12/2 12:30 JST）。受付終了は 12:15
        $dayId = orderCreateServiceDay($seed['kitchen'], '2026-12-03', '2026-12-02 03:30:00');

        orderCreatePost($seed['token'], orderCreateData([$item->id => '3']))->assertStatus(303);

        expect(orderCreateOnly()->service_day_id)->toBe($dayId)
            ->and(orderCreateCounts($seed['kitchen']))->toBe(['orders' => 1, 'days' => 1]);
    });

    it('日替わりの枠の印（is_daily）は見ず、ふつうの品目として品目の名前で写す（残った日替わりの品名は見ない・D-53）', function (): void {
        $seed = orderCreateSeed();
        $daily = orderCreateItem($seed['kitchen'], ['name' => '日替わり A', 'is_daily' => true, 'unit_price' => 750]);
        // 日替わりをなくす前に入れた品名（表は残す）
        DailyMenu::factory()->forItem($daily)->create(['service_date' => '2026-12-03', 'name' => '朴葉みそ弁当']);

        orderCreatePost($seed['token'], orderCreateData([$daily->id => '1']))->assertStatus(303);

        expect(OrderLine::query()->sole()->name)->toBe('日替わり A')
            ->and($this->stripe->calls('createCheckoutSession')[0]['lineItems'])->toBe([['name' => '日替わり A', 'unit_amount' => 750, 'quantity' => 1]]);
    });

    it('日替わりの枠の印の付いた品目は、その日の品名が無くても断らずに受ける（D-53）', function (): void {
        $seed = orderCreateSeed();
        $daily = orderCreateItem($seed['kitchen'], ['name' => '日替わり A', 'is_daily' => true, 'unit_price' => 750]);

        orderCreatePost($seed['token'], orderCreateData([$daily->id => '1']))->assertStatus(303);

        expect(OrderLine::query()->sole()->name)->toBe('日替わり A');
        $this->stripe->assertCalled('createCheckoutSession');
    });

    it('別の店に同じ日のお弁当の日があっても、QR の店の日にしか入らない（お弁当の日の id と店の id は受けない）', function (): void {
        $other = orderCreateSeed(kitchenName: '別の店');
        $otherDayId = orderCreateServiceDay($other['kitchen'], '2026-12-03', '2026-12-02 03:00:00');
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);

        orderCreatePost($seed['token'], orderCreateData([$item->id => '1'], extra: [
            'service_day_id' => $otherDayId,
            'kitchen_id' => $other['kitchen']->id,
            'site_id' => $other['site']->id,
        ]))->assertStatus(303);

        $order = orderCreateOnly();
        $day = DB::table('service_days')->where('id', $order->service_day_id)->sole();

        expect($order->service_day_id)->not->toBe($otherDayId)
            ->and($day->kitchen_id)->toBe($seed['kitchen']->id)
            ->and($order->kitchen_id)->toBe($seed['kitchen']->id)
            ->and($order->site_id)->toBe($seed['site']->id)
            ->and(orderCreateCounts($other['kitchen']))->toBe(['orders' => 0, 'days' => 1]);
    });
});

describe('断る', function (): void {
    it('受付中でない日付は断ってメニューへ戻し、お弁当の日の行も注文も作らず、Stripe を呼ばない', function (string $date, string $message, ?string $closure): void {
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);

        if ($closure !== null) {
            KitchenClosure::factory()->create(['kitchen_id' => $seed['kitchen']->id, 'date' => $closure]);
        }

        orderCreatePost($seed['token'], orderCreateData([$item->id => '1'], $date), '?date='.$date)
            ->assertRedirect('/g/'.$seed['token'].'?date='.$date)
            ->assertSessionHas('orderRefused', $message);

        expect(orderCreateCounts($seed['kitchen']))->toBe(['orders' => 0, 'days' => 0]);
        $this->stripe->assertNothingCalled();
    })->with([
        '営業しない土曜' => ['2026-12-05', '12/5（土）の注文は受け付けていません。お金は動いていません', null],
        '休業日' => ['2026-12-04', '12/4（金）の注文は受け付けていません。お金は動いていません', '2026-12-04'],
        '6 件目より先' => ['2026-12-10', '12/10（木）の注文は受け付けていません。お金は動いていません', null],
        '今日（受付は前日に終わった）' => ['2026-12-02', '12/2（水）の受付は 11:45 で終わりました。お金は動いていません', null],
        '過ぎた日' => ['2026-11-30', '11/30（月）の受付は 11:45 で終わりました。お金は動いていません', null],
    ]);

    it('受付終了（締切の 15 分前）を過ぎたら断る。受付終了ちょうども締め側', function (string $nowUtc, bool $accepted): void {
        $this->travelTo(CarbonImmutable::parse($nowUtc, 'UTC'));
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);

        $response = orderCreatePost($seed['token'], orderCreateData([$item->id => '1']));

        if ($accepted) {
            $response->assertStatus(303);
            expect(orderCreateCounts($seed['kitchen']))->toBe(['orders' => 1, 'days' => 1]);

            return;
        }

        $response->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03')
            ->assertSessionHas('orderRefused', '12/3（木）の受付は 11:45 で終わりました。お金は動いていません');
        expect(orderCreateCounts($seed['kitchen']))->toBe(['orders' => 0, 'days' => 0]);
        $this->stripe->assertNothingCalled();
    })->with([
        '受付終了の 1 秒前（11:44:59）' => ['2026-12-02 02:44:59', true],
        '受付終了ちょうど（11:45）' => ['2026-12-02 02:45:00', false],
        '締切の後（12:00）' => ['2026-12-02 03:00:00', false],
    ]);

    it('作り済みの日は行の締切と status で断る（OPEN でない・行の受付終了を過ぎた）', function (string $cutoffUtc, string $status, string $message): void {
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);
        orderCreateServiceDay($seed['kitchen'], '2026-12-03', $cutoffUtc, $status);

        orderCreatePost($seed['token'], orderCreateData([$item->id => '1']))->assertSessionHas('orderRefused', $message);

        expect(orderCreateCounts($seed['kitchen']))->toBe(['orders' => 0, 'days' => 1]);
        $this->stripe->assertNothingCalled();
    })->with([
        '締めた日' => ['2026-12-02 03:00:00', 'CLOSED', '12/3（木）の注文は受け付けていません。お金は動いていません'],
        '行の締切が早い（10:30 JST）' => ['2026-12-02 01:30:00', 'OPEN', '12/3（木）の受付は 10:15 で終わりました。お金は動いていません'],
    ]);

    it('tx の前に受付中と見た日でも、行を握った後に受け付けない日になっていたら断り、注文を作らない', function (Closure $change): void {
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);
        orderCreateAfterDayRow(fn () => $change($seed));

        orderCreatePost($seed['token'], orderCreateData([$item->id => '1']))
            ->assertSessionHas('orderRefused', '12/3（木）の注文は受け付けていません。お金は動いていません');

        expect(orderCreateCounts($seed['kitchen']))->toBe(['orders' => 0, 'days' => 1]);
        $this->stripe->assertNothingCalled();
    })->with([
        '締めた' => [function (array $seed): void {
            DB::table('service_days')->where('kitchen_id', $seed['kitchen']->id)->update(['status' => 'CLOSED']);
        }],
        '休業日' => [function (array $seed): void {
            DB::table('kitchen_closures')->insert([
                'kitchen_id' => $seed['kitchen']->id,
                'date' => '2026-12-03',
                'created_at' => '2026-12-02 01:28:00.000000',
            ]);
        }],
    ]);

    it('Stripe の env が欠けていたら「ただいま受け付けていません」で断り、何も作らない（A-10）', function (): void {
        $this->stripe = FakeStripeGateway::install(configured: false);
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);

        orderCreatePost($seed['token'], orderCreateData([$item->id => '1']))
            ->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03')
            ->assertSessionHas('orderRefused', 'ただいま受け付けていません');

        expect(orderCreateCounts($seed['kitchen']))->toBe(['orders' => 0, 'days' => 0]);
        $this->stripe->assertNothingCalled();
    });

    it('決済画面を作れなければ、注文を EXPIRED にして監査を 1 行（GUEST）書き、メニューへ戻す', function (StripeRequestFailed $failure): void {
        $this->stripe->willThrow('createCheckoutSession', $failure);
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);

        orderCreatePost($seed['token'], orderCreateData([$item->id => '1']))
            ->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03')
            ->assertSessionHas('orderRefused', '決済の画面を開けませんでした。もう一度お試しください。お金は動いていません');

        $order = orderCreateOnly();
        $audit = AuditLog::query()->sole();

        expect($order->status)->toBe(OrderStatus::Expired)
            ->and($order->checkout_session_id)->toBeNull()
            ->and($audit->actor_type)->toBe(ActorType::Guest)
            ->and($audit->actor_id)->toBeNull()
            ->and($audit->action)->toBe('order.checkout_failed')
            ->and($audit->target_type)->toBe('order')
            ->and($audit->target_id)->toBe((string) $order->id)
            ->and($audit->metadata)->toEqual(['detail' => ['status' => 'EXPIRED', 'error' => class_basename($failure)]]);
        $this->stripe->assertCalled('createCheckoutSession');
        $this->stripe->assertQueueEmpty();
    })->with([
        '打ち切り' => [new StripeTimedOut('打ち切り')],
        '断られた' => [new StripeRequestFailed('断られた', 400, 'parameter_invalid_integer')],
    ]);

    it('選んだ品目に、その店のその日に頼めない物があれば断り、お弁当の日の行も注文も作らない', function (Closure $pick): void {
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);
        $other = $pick($seed['kitchen']);

        orderCreatePost($seed['token'], orderCreateData([$item->id => '1', $other => '1']))
            ->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03')
            ->assertSessionHas('orderRefused', '選んだお弁当に、いま頼めない物があります。選び直してください。お金は動いていません');

        // 品目の誤り（でたらめの id も）では、注文の無い日の行を作らない（行がある日は曜日を見ずに受付中になる）
        expect(DB::table('orders')->count())->toBe(0)
            ->and(orderCreateCounts($seed['kitchen']))->toBe(['orders' => 0, 'days' => 0]);
        $this->stripe->assertNothingCalled();
    })->with([
        '別の店の品目' => [fn (Kitchen $kitchen): int => orderCreateItem(orderCreateSeed(kitchenName: '別の店')['kitchen'])->id],
        '休みの品目' => [fn (Kitchen $kitchen): int => orderCreateItem($kitchen, ['is_resting' => true])->id],
        '消した品目' => [function (Kitchen $kitchen): int {
            $item = orderCreateItem($kitchen);
            $item->delete();

            return $item->id;
        }],
        '無い品目' => [fn (Kitchen $kitchen): int => 999999],
    ]);

    it('開けない QR は一律 404 で、何も作らない', function (Closure $break): void {
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);
        $token = $break($seed);

        orderCreatePost($token, orderCreateData([$item->id => '1']))->assertNotFound();

        expect(orderCreateCounts($seed['kitchen']))->toBe(['orders' => 0, 'days' => 0]);
        $this->stripe->assertNothingCalled();
    })->with([
        '知らないトークン' => [fn (array $seed): string => Tokens::generate()],
        '止めた現場' => [function (array $seed): string {
            DB::table('sites')->where('id', $seed['site']->id)->update(['stopped_at' => now()]);

            return $seed['token'];
        }],
        '公開を下ろした店' => [function (array $seed): string {
            DB::table('kitchens')->where('id', $seed['kitchen']->id)->update(['published_at' => null]);

            return $seed['token'];
        }],
    ]);

    it('tx の前に開けた QR でも、行を握った後に現場を止めていたら一律 404 で、注文を作らない', function (): void {
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);
        orderCreateAfterDayRow(function () use ($seed): void {
            DB::table('sites')->where('id', $seed['site']->id)->update(['stopped_at' => '2026-12-02 01:28:00.000000']);
        });

        orderCreatePost($seed['token'], orderCreateData([$item->id => '1']))->assertNotFound();

        expect(orderCreateCounts($seed['kitchen']))->toBe(['orders' => 0, 'days' => 1]);
        $this->stripe->assertNothingCalled();
    });
});

/**
 * お弁当の日の行を作る文（INSERT … ON DUPLICATE KEY UPDATE）の直後に 1 回だけ $change を走らせる（tx1 の前に別の操作が確定した形）。
 */
function orderCreateAfterDayRow(Closure $change): void
{
    $done = false;

    DB::listen(function (QueryExecuted $query) use ($change, &$done): void {
        if ($done || ! str_contains(strtolower($query->sql), 'on duplicate key update')) {
            return;
        }

        $done = true;
        $change();
    });
}
