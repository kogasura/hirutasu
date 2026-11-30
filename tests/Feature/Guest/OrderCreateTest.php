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
use Dom\HTMLDocument;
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
*/

/** 見本の場面の今（JST の 2026-12-02 10:28） */
const ORDER_CREATE_NOW = '2026-12-02 01:28:00';

/** 今の承諾の文の版（config の hirutasu.consent.guest_notice_version） */
const ORDER_CREATE_CONSENT = '2026-12-trial';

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
    return ['service_date' => $date, 'qty' => $qty, 'consent_version' => ORDER_CREATE_CONSENT, ...$extra];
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

/**
 * 応答の HTML を DOM に読む。
 */
function orderCreateDom(TestResponse $response): HTMLDocument
{
    return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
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
            ->and($order->notice_consent_version)->toBe(ORDER_CREATE_CONSENT);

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

    it('日替わりの枠は、その日の品名で写す', function (): void {
        $seed = orderCreateSeed();
        $daily = orderCreateItem($seed['kitchen'], ['name' => '日替わり A', 'is_daily' => true, 'unit_price' => 750]);
        DailyMenu::factory()->forItem($daily)->create(['service_date' => '2026-12-03', 'name' => '朴葉みそ弁当']);
        DailyMenu::factory()->forItem($daily)->create(['service_date' => '2026-12-04', 'name' => '生姜焼き弁当']);

        orderCreatePost($seed['token'], orderCreateData([$daily->id => '1']))->assertStatus(303);

        expect(OrderLine::query()->sole()->name)->toBe('朴葉みそ弁当')
            ->and($this->stripe->calls('createCheckoutSession')[0]['lineItems'])->toBe([['name' => '朴葉みそ弁当', 'unit_amount' => 750, 'quantity' => 1]]);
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

    it('tx の前に受付中と見た日でも、行を握った後に締めていたら断り、注文を作らない', function (): void {
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);
        orderCreateAfterDayRow(function () use ($seed): void {
            DB::table('service_days')->where('kitchen_id', $seed['kitchen']->id)->update(['status' => 'CLOSED']);
        });

        orderCreatePost($seed['token'], orderCreateData([$item->id => '1']))
            ->assertSessionHas('orderRefused', '12/3（木）の注文は受け付けていません。お金は動いていません');

        expect(orderCreateCounts($seed['kitchen']))->toBe(['orders' => 0, 'days' => 1]);
        $this->stripe->assertNothingCalled();
    });

    it('tx の前に受付中と見た日でも、行を握った後に休業日の行があれば断り、注文を作らない', function (): void {
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);
        orderCreateAfterDayRow(function () use ($seed): void {
            DB::table('kitchen_closures')->insert([
                'kitchen_id' => $seed['kitchen']->id,
                'date' => '2026-12-03',
                'created_at' => '2026-12-02 01:28:00.000000',
            ]);
        });

        orderCreatePost($seed['token'], orderCreateData([$item->id => '1']))
            ->assertSessionHas('orderRefused', '12/3（木）の注文は受け付けていません。お金は動いていません');

        expect(orderCreateCounts($seed['kitchen']))->toBe(['orders' => 0, 'days' => 1]);
        $this->stripe->assertNothingCalled();
    });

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

    it('選んだ品目に、その店のその日に頼めない物があれば断り、何も作らない', function (Closure $pick): void {
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);
        $other = $pick($seed['kitchen']);

        orderCreatePost($seed['token'], orderCreateData([$item->id => '1', $other => '1']))
            ->assertSessionHas('orderRefused', '選んだお弁当に、いま頼めない物があります。選び直してください。お金は動いていません');

        expect(DB::table('orders')->count())->toBe(0);
        $this->stripe->assertNothingCalled();
    })->with([
        '別の店の品目' => [fn (Kitchen $kitchen): int => orderCreateItem(orderCreateSeed(kitchenName: '別の店')['kitchen'])->id],
        '休みの品目' => [fn (Kitchen $kitchen): int => orderCreateItem($kitchen, ['is_resting' => true])->id],
        '消した品目' => [function (Kitchen $kitchen): int {
            $item = orderCreateItem($kitchen);
            $item->delete();

            return $item->id;
        }],
        'その日の品名が無い日替わり' => [function (Kitchen $kitchen): int {
            $daily = orderCreateItem($kitchen, ['is_daily' => true]);
            DailyMenu::factory()->forItem($daily)->create(['service_date' => '2026-12-04', 'name' => 'あさっての B']);

            return $daily->id;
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

describe('入力の誤り', function (): void {
    it('数の誤り（JS の無い端末で 120）は、メニューへ戻して打った数を残し、その品目の下に出す（見本 m5）', function (): void {
        $seed = orderCreateSeed();
        $karaage = orderCreateItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'sort_order' => 0]);
        $sake = orderCreateItem($seed['kitchen'], ['name' => '焼き鮭弁当', 'sort_order' => 1]);

        // 戻った画面で誤りを見る（ここで session を読むと、テストの中だけ誤りの束を 2 回組み直して空になるので読まない）
        orderCreatePost($seed['token'], orderCreateData([$karaage->id => '120', $sake->id => '0']))
            ->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03');

        $dom = orderCreateDom($this->get('/g/'.$seed['token'].'?date=2026-12-03')->assertOk());
        $input = $dom->querySelector('input[name="qty['.$karaage->id.']"]');
        $other = $dom->querySelector('input[name="qty['.$sake->id.']"]');

        expect($input?->getAttribute('value'))->toBe('120')
            ->and($input?->getAttribute('aria-invalid'))->toBe('true')
            ->and($input?->getAttribute('aria-describedby'))->toBe('g-item-'.$karaage->id.'-err')
            ->and(trim((string) $dom->getElementById('g-item-'.$karaage->id.'-err')?->textContent))->toBe('＊1〜99 で入れてください')
            ->and($other?->getAttribute('value'))->toBe('0')
            ->and($other?->hasAttribute('aria-invalid'))->toBeFalse();

        expect(DB::table('service_days')->count())->toBe(0);
        $this->stripe->assertNothingCalled();
    });

    it('形の違う入力は断ってメニューへ戻し、何も作らない', function (Closure $data, string $field, string $message): void {
        $seed = orderCreateSeed();
        $items = [orderCreateItem($seed['kitchen'])];

        for ($i = 0; $i < 20; $i++) {
            $items[] = orderCreateItem($seed['kitchen']);
        }

        $ids = array_map(fn (MenuItem $item): int => $item->id, $items);

        orderCreatePost($seed['token'], $data($ids))
            ->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03')
            ->assertSessionHasErrors([str_replace('{first}', (string) $ids[0], $field) => $message]);

        expect(DB::table('service_days')->count())->toBe(0)
            ->and(DB::table('orders')->count())->toBe(0);
        $this->stripe->assertNothingCalled();
    })->with([
        'どれも 0' => [fn (array $ids): array => orderCreateData([$ids[0] => '0', $ids[1] => '']), 'qty', 'お弁当の数を入れてください'],
        '数が無い' => [fn (array $ids): array => ['service_date' => '2026-12-03', 'consent_version' => ORDER_CREATE_CONSENT], 'qty', 'お弁当の数を入れてください'],
        '21 種類' => [fn (array $ids): array => orderCreateData(array_fill_keys($ids, '1')), 'qty', '1 回に 20 種類までです'],
        '負の数' => [fn (array $ids): array => orderCreateData([$ids[0] => '-1']), 'qty.{first}', '1〜99 で入れてください'],
        '数でない字' => [fn (array $ids): array => orderCreateData([$ids[0] => 'abc']), 'qty.{first}', '1〜99 で入れてください'],
        '小数' => [fn (array $ids): array => orderCreateData([$ids[0] => '1.5']), 'qty.{first}', '1〜99 で入れてください'],
        '配列' => [fn (array $ids): array => orderCreateData([$ids[0] => ['1']]), 'qty.{first}', '1〜99 で入れてください'],
        '品目の鍵が数でない' => [fn (array $ids): array => orderCreateData(['x' => '1']), 'qty', 'お弁当を選び直してください'],
        '日付の形が違う' => [fn (array $ids): array => orderCreateData([$ids[0] => '1'], '2026-12-3'), 'service_date', 'お弁当の日を選び直してください'],
        '無い日付' => [fn (array $ids): array => orderCreateData([$ids[0] => '1'], '2026-02-30'), 'service_date', 'お弁当の日を選び直してください'],
        '日付が無い' => [fn (array $ids): array => ['qty' => [$ids[0] => '1'], 'consent_version' => ORDER_CREATE_CONSENT], 'service_date', 'お弁当の日を選び直してください'],
        '承諾の版が古い' => [fn (array $ids): array => orderCreateData([$ids[0] => '1'], extra: ['consent_version' => '2026-11-old']), 'consent_version', '内容を確かめて、もう一度「決済へ」を押してください'],
        '承諾の版が無い' => [fn (array $ids): array => ['service_date' => '2026-12-03', 'qty' => [$ids[0] => '1']], 'consent_version', '内容を確かめて、もう一度「決済へ」を押してください'],
    ]);

    it('1〜99 と 20 種類ちょうどは通る', function (): void {
        $seed = orderCreateSeed();
        $qty = [];

        for ($i = 0; $i < 20; $i++) {
            $qty[orderCreateItem($seed['kitchen'], ['unit_price' => 100])->id] = $i === 0 ? '99' : '1';
        }

        orderCreatePost($seed['token'], orderCreateData($qty))->assertStatus(303);

        expect(OrderLine::query()->count())->toBe(20)
            ->and(orderCreateOnly()->amount)->toBe(100 * 99 + 100 * 19);
    });
});

describe('メニューの画面', function (): void {
    it('「決済へ」の form は今の URL へ送り（トークンを書かない）、日付・承諾の版を持ち、数の欄はその form に入る', function (): void {
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);

        $response = $this->get('/g/'.$seed['token'].'?date=2026-12-04')->assertOk();
        $dom = orderCreateDom($response);
        $form = $dom->getElementById('g-order');

        expect($form?->getAttribute('method'))->toBe('POST')
            ->and($form?->getAttribute('action'))->toBe('')
            ->and($dom->querySelector('#g-order input[name="service_date"]')?->getAttribute('value'))->toBe('2026-12-04')
            ->and($dom->querySelector('#g-order input[name="consent_version"]')?->getAttribute('value'))->toBe(ORDER_CREATE_CONSENT)
            ->and($dom->querySelector('#g-order input[name="_token"]'))->not->toBeNull()
            ->and($dom->querySelector('input[name="qty['.$item->id.']"]')?->getAttribute('form'))->toBe('g-order')
            ->and(trim((string) $dom->querySelector('#g-order button[type="submit"]')?->textContent))->toContain('決済へ');

        $response->assertDontSee($seed['token'], false);
    });

    it('断って戻ったメニューは、上に理由を出し、近い受付中の日を選ぶ（見本 m4）。灰色の字が無い', function (): void {
        $seed = orderCreateSeed();
        $item = orderCreateItem($seed['kitchen']);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 02:46:00', 'UTC'));

        $response = orderCreatePost($seed['token'], orderCreateData([$item->id => '1']));
        $html = (string) $this->get((string) $response->headers->get('Location'))->assertOk()->getContent();
        $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $notice = $dom->querySelector('.notice.notice--alert[role="alert"]');

        expect(trim((string) $notice?->textContent))->toBe('12/3（木）の受付は 11:45 で終わりました。お金は動いていません')
            ->and($dom->querySelector('#g-order input[name="service_date"]')?->getAttribute('value'))->toBe('2026-12-04')
            ->and($html)->not->toMatch('/\sstyle\s*=/i');

        // 知らせの部品の字の色は、灰でない色だけ
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(public_path('css/app.css')));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
        $colors = [];

        foreach ($rules as [, $selector, $body]) {
            if (preg_match('/\.(notice|notice--alert|error)(?![\w-])/', $selector) === 1 && preg_match_all('/(?<![\w-])color\s*:\s*([^;]+)/', $body, $values) > 0) {
                $colors = [...$colors, ...array_map(fn (string $value): string => strtolower(trim($value)), $values[1])];
            }
        }

        expect($colors)->not->toBe([]);

        foreach ($colors as $color) {
            // GuestEntryTest と同じ許しの一覧（--text-1〜3 は --gray-900 と同じ字の色）
            expect($color)->toBeIn(['var(--text-1)', 'var(--text-2)', 'var(--text-3)', 'var(--key-900)', 'var(--key-1000)', 'var(--success)', 'var(--error)', 'var(--white)', 'inherit', 'currentcolor']);
        }
    });
});
