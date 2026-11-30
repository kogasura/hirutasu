<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Scopes\KitchenScope;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use App\Support\Stripe\Exceptions\StripeTimedOut;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeGateway;

uses(RefreshDatabase::class);

/*
| 注文者の注文の作成（POST /g/{token}・M3 の計画 PR-8）のうち、受付中の日の判定がメニューと同じか（D-45）・
| 合計の金額の範囲（50〜99,999,999 円・設計書 §6-3 G-2）・断って戻すときに打った数を残すかを HTTP で確かめる。
| 作る・断るの基本は OrderCreateTest.php、入力の誤りは OrderCreateInputTest.php で見る。
| 時刻は同じく 2026-12-02（水）10:28（JST）に止める。店は月〜金に営業する。受付中の日は 12/3・12/4・12/7・12/8・12/9。
*/

/** 見本の場面の今（JST の 2026-12-02 10:28） */
const ORDER_RULES_NOW = '2026-12-02 01:28:00';

/**
 * 掲載中の店（月〜金）・現場・QR・今効く売り手の版を置き、QR のトークンと店と現場と売り手の版を返す。
 *
 * @return array{token: string, kitchen: Kitchen, site: Site, seller: Seller}
 */
function orderRulesSeed(): array
{
    $kitchen = Kitchen::factory()->create([
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create(['markup' => 0]);
    $token = Tokens::generate();
    SiteQr::factory()->create([
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'token_hash' => app(Tokens::class)->hash($token),
    ]);
    $seller = Seller::factory()->create(['valid_from' => now()->subDay()]);

    return ['token' => $token, 'kitchen' => $kitchen, 'site' => $site, 'seller' => $seller];
}

/**
 * 店の品目を 1 つ作る。
 *
 * @param  array<string, mixed>  $attributes
 */
function orderRulesItem(Kitchen $kitchen, array $attributes = []): MenuItem
{
    return MenuItem::factory()->create(['kitchen_id' => $kitchen->id, ...$attributes]);
}

/**
 * メニュー（その日を選んだ画面）から「決済へ」を押す。
 *
 * @param  array<int|string, mixed>  $qty
 */
function orderRulesPost(string $token, array $qty, string $date = '2026-12-03'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->from('/g/'.$token.'?date='.$date)
        ->post('/g/'.$token, [
            'service_date' => $date,
            'qty' => $qty,
            'consent_version' => config()->string('hirutasu.consent.guest_notice_version'),
        ]);
}

/**
 * その店の注文の数とお弁当の日の行の数。
 *
 * @return array{orders: int, days: int}
 */
function orderRulesCounts(Kitchen $kitchen): array
{
    return [
        'orders' => DB::table('orders')->where('kitchen_id', $kitchen->id)->count(),
        'days' => DB::table('service_days')->where('kitchen_id', $kitchen->id)->count(),
    ];
}

/**
 * 作り済みのお弁当の日に、その status の注文を DB に直に 1 つ足す（曜日を外す前にできた形）。
 *
 * @param  array{token: string, kitchen: Kitchen, site: Site, seller: Seller}  $seed
 */
function orderRulesExistingOrder(array $seed, int $serviceDayId, string $status): void
{
    DB::table('orders')->insert([
        'service_day_id' => $serviceDayId,
        'site_id' => $seed['site']->id,
        'kitchen_id' => $seed['kitchen']->id,
        'status' => $status,
        // PAID と、PAID から取り消した CANCELED は受取番号を持つ（CHECK）
        'receipt_no' => in_array($status, ['PAID', 'CANCELED'], true) ? 1 : null,
        'paid_at' => $status === 'PAID' ? '2026-12-01 01:00:00.000000' : null,
        'hold_expires_at' => '2026-12-01 01:10:00.000000',
        'livemode' => false,
        'amount' => 650,
        'site_name_snapshot' => $seed['site']->name,
        'site_prefecture_snapshot' => $seed['site']->prefecture,
        'site_address_snapshot' => $seed['site']->address,
        'seller_id' => $seed['seller']->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'access_token_hash' => hash('sha256', Str::random(16)),
        'notice_consent_version' => '2026-11-01',
        'created_at' => '2026-12-01 01:00:00.000000',
        'updated_at' => '2026-12-01 01:00:00.000000',
    ]);
}

/**
 * メニューの日の選択肢（リンクの日付）。
 *
 * @return list<string>
 */
function orderRulesMenuDays(string $token): array
{
    $content = (string) test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->get('/g/'.$token)->assertOk()->getContent();
    $dom = HTMLDocument::createFromString($content, LIBXML_NOERROR);
    $dates = [];

    foreach ($dom->querySelectorAll('.g-days a') as $link) {
        $dates[] = substr((string) $link->getAttribute('href'), strlen('?date='));
    }

    return $dates;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(ORDER_RULES_NOW, 'UTC'));
    $this->stripe = FakeStripeGateway::install();
});

describe('受付中の日の判定（メニューと同じ）', function (): void {
    it('営業する曜日を外した後は、PAID か PENDING の注文がある日だけ注文を受け、メニューの日の選択肢と食い違わない（:dataset）', function (?string $status, bool $accepted): void {
        $seed = orderRulesSeed();
        $item = orderRulesItem($seed['kitchen']);
        // 12-05 は土曜（月〜金の店では営業しない曜日）。行と注文は曜日を外す前にできた形
        $dayId = DB::table('service_days')->insertGetId([
            'kitchen_id' => $seed['kitchen']->id,
            'service_date' => '2026-12-05',
            'cutoff_at' => '2026-12-04 03:00:00.000000',
            'created_at' => '2026-12-01 00:00:00.000000',
            'updated_at' => '2026-12-01 00:00:00.000000',
        ]);

        if ($status !== null) {
            orderRulesExistingOrder($seed, $dayId, $status);
        }

        $before = orderRulesCounts($seed['kitchen']);

        expect(in_array('2026-12-05', orderRulesMenuDays($seed['token']), true))->toBe($accepted);

        $response = orderRulesPost($seed['token'], [$item->id => '1'], '2026-12-05');

        if ($accepted) {
            $response->assertStatus(303);
            expect(orderRulesCounts($seed['kitchen']))->toBe(['orders' => $before['orders'] + 1, 'days' => 1])
                ->and(Order::query()->withoutGlobalScope(KitchenScope::class)->latest('id')->first()?->service_day_id)->toBe($dayId);
            $this->stripe->assertCalled('createCheckoutSession');

            return;
        }

        $response->assertRedirect('/g/'.$seed['token'].'?date=2026-12-05')
            ->assertSessionHas('orderRefused', '12/5（土）の注文は受け付けていません。お金は動いていません');
        expect(orderRulesCounts($seed['kitchen']))->toBe($before);
        $this->stripe->assertNothingCalled();
    })->with([
        'PAID' => ['PAID', true],
        'PENDING' => ['PENDING', true],
        'CANCELED' => ['CANCELED', false],
        'EXPIRED' => ['EXPIRED', false],
        '注文が無い' => [null, false],
    ]);
});

describe('合計の金額の範囲（50〜99,999,999 円）', function (): void {
    it('範囲の外は Stripe を呼ぶ前に断り、お弁当の日の行も注文も作らない。境目の金額は受ける（:dataset）', function (array $lines, int $amount, bool $accepted): void {
        $seed = orderRulesSeed();
        $qty = [];

        foreach ($lines as [$price, $count]) {
            $qty[orderRulesItem($seed['kitchen'], ['unit_price' => $price])->id] = (string) $count;
        }

        $response = orderRulesPost($seed['token'], $qty);

        if ($accepted) {
            $response->assertStatus(303);
            expect(Order::query()->withoutGlobalScope(KitchenScope::class)->sole()->amount)->toBe($amount);
            $this->stripe->assertCalled('createCheckoutSession');

            return;
        }

        $response->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03')
            ->assertSessionHas('orderRefused', '合計の金額が受け付けられる範囲を外れています。お金は動いていません');
        expect(orderRulesCounts($seed['kitchen']))->toBe(['orders' => 0, 'days' => 0]);
        $this->stripe->assertNothingCalled();
    })->with([
        '0 円の品目だけ' => [[[0, 3]], 0, false],
        '49 円' => [[[49, 1]], 49, false],
        '50 円' => [[[50, 1]], 50, true],
        '99,999,999 円' => [[...array_fill(0, 10, [100000, 99]), [10101, 99]], 99_999_999, true],
        '100,000,000 円' => [[...array_fill(0, 10, [100000, 99]), [100000, 10]], 100_000_000, false],
    ]);

    it('tx の前に範囲の中と見た後に値段が下がって範囲の外になっていたら、tx1 で断り、注文を作らない', function (): void {
        $seed = orderRulesSeed();
        $item = orderRulesItem($seed['kitchen'], ['unit_price' => 50]);
        $done = false;

        // お弁当の日の行を作る文の直後（tx1 の前）に、店が値段を 0 円にした形
        DB::listen(function (QueryExecuted $query) use ($item, &$done): void {
            if ($done || ! str_contains(strtolower($query->sql), 'on duplicate key update')) {
                return;
            }

            $done = true;
            DB::table('menu_items')->where('id', $item->id)->update(['unit_price' => 0]);
        });

        orderRulesPost($seed['token'], [$item->id => '1'])
            ->assertSessionHas('orderRefused', '合計の金額が受け付けられる範囲を外れています。お金は動いていません');

        expect($done)->toBeTrue()
            ->and(orderRulesCounts($seed['kitchen']))->toBe(['orders' => 0, 'days' => 1]);
        $this->stripe->assertNothingCalled();
    });
});

describe('断って戻すときの打った数', function (): void {
    it('押し直せる断り（決済画面を作れない・受け付けていない）は、打った数だけを残してメニューへ戻す', function (bool $configured, string $message): void {
        $this->stripe = FakeStripeGateway::install(configured: $configured);
        $this->stripe->willThrow('createCheckoutSession', new StripeTimedOut('打ち切り'));
        $seed = orderRulesSeed();
        $karaage = orderRulesItem($seed['kitchen'], ['sort_order' => 0]);
        $sake = orderRulesItem($seed['kitchen'], ['sort_order' => 1]);

        orderRulesPost($seed['token'], [$karaage->id => '3', $sake->id => '0'])
            ->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03')
            ->assertSessionHas('orderRefused', $message);

        expect(session()->getOldInput())->toBe(['qty' => [$karaage->id => '3', $sake->id => '0']]);

        $content = (string) $this->get('/g/'.$seed['token'].'?date=2026-12-03')->assertOk()->getContent();
        $dom = HTMLDocument::createFromString($content, LIBXML_NOERROR);

        expect($dom->querySelector('input[name="qty['.$karaage->id.']"]')?->getAttribute('value'))->toBe('3')
            ->and($dom->querySelector('input[name="qty['.$sake->id.']"]')?->getAttribute('value'))->toBe('0');
    })->with([
        '決済画面を作れない' => [true, '決済の画面を開けませんでした。もう一度お試しください。お金は動いていません'],
        'Stripe の env が欠けている' => [false, 'ただいま受け付けていません'],
    ]);

    it('ほかの断り（受付中でない・受付終了・頼めない品目・金額の範囲の外）は、打った数を残さない', function (string $date, Closure $pick, string $message): void {
        $seed = orderRulesSeed();
        $item = orderRulesItem($seed['kitchen']);

        orderRulesPost($seed['token'], [$item->id => '2'] + $pick($seed['kitchen']), $date)
            ->assertSessionHas('orderRefused', $message);

        expect(session()->hasOldInput())->toBeFalse();
        $this->stripe->assertNothingCalled();
    })->with([
        '受付中でない' => ['2026-12-05', fn (Kitchen $kitchen): array => [], '12/5（土）の注文は受け付けていません。お金は動いていません'],
        '受付終了' => ['2026-12-02', fn (Kitchen $kitchen): array => [], '12/2（水）の受付は 11:45 で終わりました。お金は動いていません'],
        '頼めない品目' => [
            '2026-12-03',
            fn (Kitchen $kitchen): array => [orderRulesItem($kitchen, ['is_resting' => true])->id => '1'],
            '選んだお弁当に、いま頼めない物があります。選び直してください。お金は動いていません',
        ],
        '金額の範囲の外' => [
            '2026-12-03',
            // 100,000 円 × 99 食 × 11 品目（108,900,000 円）
            fn (Kitchen $kitchen): array => array_fill_keys(array_map(fn (): int => orderRulesItem($kitchen, ['unit_price' => 100000])->id, range(1, 11)), '99'),
            '合計の金額が受け付けられる範囲を外れています。お金は動いていません',
        ],
    ]);
});
