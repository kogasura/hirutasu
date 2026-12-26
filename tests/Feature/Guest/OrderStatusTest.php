<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use App\Support\StateWrites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| 注文者の完了画面（G-02・/g/order/{token}）と読み直しの JSON（/g/order/{token}/status）を HTTP で確かめる（設計書 §6-3 G-4・
| §13-2・§13-3・M3 の計画 PR-10a）。ログインしない。
| 状態ごとの出し分け（確認中・支払い済み・時間切れ・受け付けられなかった支払い）・別の人の注文が出ない・
| 消したトークンと QR のトークンで一律 404・JSON の形・レート制限（完了画面のトークンごと）を見る。
| 形の悪いトークンの 404 と灰色の字は Guard（RouteCoverage・ViewRules）が全部の画面で見る。
| 注文の行は DB に直に足す（作る経路は PR-8・factory はまだ無い）。
*/

/**
 * 店・現場・QR・売り手の版・お弁当の日（2026-12-03・木）・注文 1 件（明細 2 行・合計 2,000 円）を置き、完了画面のトークンを返す。
 * 状態の列は $order で上書きする（PAID なら receipt_no と paid_at も渡す）。
 *
 * @param  array<string, mixed>  $order
 * @return array{token: string, orderId: int, kitchen: Kitchen, site: Site}
 */
function guestOrderSeed(array $order = [], string $kitchenName = 'おんたけ弁当', string $siteName = '福島 庁舎改修現場', array $lines = [['唐揚げ弁当', 650, 2], ['焼き鮭弁当', 700, 1]]): array
{
    $kitchen = Kitchen::factory()->create([
        'name' => $kitchenName,
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create(['name' => $siteName]);
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    $seller = Seller::query()->first() ?? Seller::factory()->create(['valid_from' => now()->subDay()]);

    $dayId = DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => '2026-12-03',
        'cutoff_at' => '2026-12-02 03:00:00.000000',
        'created_at' => '2026-12-02 01:00:00.000000',
        'updated_at' => '2026-12-02 01:00:00.000000',
    ]);

    $token = Tokens::generate();
    $amount = array_sum(array_map(fn (array $line): int => $line[1] * $line[2], $lines));

    $orderId = DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'hold_expires_at' => '2026-12-02 01:40:00.000000',
        'livemode' => true,
        'amount' => $amount,
        'site_name_snapshot' => $site->name,
        'site_prefecture_snapshot' => $site->prefecture,
        'site_address_snapshot' => $site->address,
        'seller_id' => $seller->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'access_token_hash' => app(Tokens::class)->hash($token),
        'notice_consent_version' => '2026-12-01',
        'created_at' => '2026-12-02 01:30:00.000000',
        'updated_at' => '2026-12-02 01:30:00.000000',
        ...$order,
    ]);

    foreach ($lines as [$name, $price, $quantity]) {
        $menuItemId = MenuItem::factory()->create(['kitchen_id' => $kitchen->id])->id;
        DB::table('order_lines')->insert([
            'order_id' => $orderId,
            'menu_item_id' => $menuItemId,
            'name' => $name,
            'unit_price' => $price,
            'sale_price' => $price,
            'tax_category' => 'REDUCED',
            'tax_rate' => 8,
            'quantity' => $quantity,
            'created_at' => '2026-12-02 01:30:00.000000',
        ]);
    }

    return ['token' => $token, 'orderId' => $orderId, 'kitchen' => $kitchen, 'site' => $site];
}

/** 支払い済み（受取番号 12・JST 2026-12-02 10:31 に支払い・即時決済で代金も確定済み） */
function guestOrderPaid(array $extra = []): array
{
    return ['status' => 'PAID', 'receipt_no' => 12, 'paid_at' => '2026-12-02 01:31:00.000000', 'capture_status' => 'CAPTURED', 'captured_at' => '2026-12-02 01:31:00.000000', ...$extra];
}

function guestOrderGet(string $token, string $ip = '203.0.113.10'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->get('/g/order/'.$token);
}

function guestOrderStatusGet(string $token, string $ip = '203.0.113.10'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->getJson('/g/order/'.$token.'/status');
}

describe('確認中（PENDING）', function (): void {
    it('確認中の字・お届けの日・中身・合計を出し、読み直しの JSON の URL を orderStatus に渡す', function (): void {
        config(['hirutasu.launched' => false]);
        $seed = guestOrderSeed();

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSee('<title>ご注文｜ひるたす</title>', false)
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertSee('x-data="orderStatus"', false)
            ->assertSee('data-status-url="'.route('public.guest.order.status', ['token' => $seed['token']]).'"', false)
            ->assertSee('<noscript><meta http-equiv="refresh" content="10"></noscript>', false)
            ->assertSeeInOrder([
                '<p class="g-trial">',
                '<h1>ご注文</h1>',
                '<p class="g-maker">福島 庁舎改修現場・おんたけ弁当</p>',
                '<span class="state state--open">確認中</span>',
                'お支払いを確かめています',
                // 10 回で止めた後にだけ出す（JS が出す）
                '<template x-if="exhausted">',
                'もう一度確かめる',
                '</template>',
                '午前中にお届け',
                '<p class="k-day__date">12/3（木）</p>',
                '唐揚げ弁当', '1,300 円', '2<span class="unit">食</span>',
                '焼き鮭弁当', '700 円', '1<span class="unit">食</span>',
                '<b class="num">2,000</b>',
                'href="'.route('public.guest.legal').'">特定商取引法に基づく表記</a>',
                'href="'.route('public.guest.privacy').'">プライバシー</a>',
            ], false)
            ->assertDontSee('受取番号')
            ->assertDontSee('試験の注文です');
    });
});

describe('支払い済み（PAID）', function (): void {
    it('支払った日時・受取番号・中身を出し、読み直さない', function (): void {
        $seed = guestOrderSeed(guestOrderPaid());

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<span class="state state--done">支払い済み</span>',
                '<span class="g-when num">12/2（水）10:31</span>',
                '受取番号',
                '<b>No.0012</b>',
                '<p class="k-day__date">12/3（木）</p>',
                '唐揚げ弁当',
                '焼き鮭弁当',
                '<b class="num">2,000</b>',
            ], false)
            ->assertDontSee('x-data="orderStatus"', false)
            ->assertDontSee('http-equiv="refresh"', false)
            ->assertDontSee('確認中')
            ->assertDontSee('試験の注文です');
    });
});

describe('仮押さえで受けた注文（D-116）', function (): void {
    it('代金の確定の前は「ご注文済み」と、代金を確定する時を出す', function (): void {
        $seed = guestOrderSeed(guestOrderPaid(['capture_status' => 'AUTHORIZED', 'captured_at' => null]));

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<span class="state state--done">ご注文済み</span>',
                '<p class="g-text">代金は、受付の締切の後に確定します</p>',
                '<b>No.0012</b>',
            ], false)
            ->assertDontSee('支払い済み');
    });

    it('代金を確定できなかった注文は「ご注文済み」のまま、代金を確定する時を出さない', function (): void {
        $seed = guestOrderSeed(guestOrderPaid(['capture_status' => 'CAPTURE_FAILED', 'captured_at' => null]));

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSee('<span class="state state--done">ご注文済み</span>', false)
            ->assertDontSee('の後に確定します')
            ->assertDontSee('支払い済み');
    });

    it('解除する注文は「代金はいただきません」を出し、返金の字を出さない', function (array $order, string $text): void {
        $seed = guestOrderSeed(['status' => 'CANCELED', ...$order]);

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<p class="g-big">'.$text.'</p>',
                'カードの利用枠に戻るまで、数日かかることがあります。',
            ], false)
            // 字の形（g-text）は print.css が持つ
            ->assertSee('css/print.css', false)
            ->assertDontSee('返金')
            ->assertDontSee('領収書');
    })->with([
        '取り消した（解除の手続き中）' => [['receipt_no' => 12, 'paid_at' => '2026-12-02 01:31:00.000000', 'capture_status' => 'RELEASING'], '取り消しました。代金はいただきません。'],
        '取り消した（解除済み）' => [['receipt_no' => 12, 'paid_at' => '2026-12-02 01:31:00.000000', 'capture_status' => 'RELEASED'], '取り消しました。代金はいただきません。'],
        '受けられなかった支払い' => [['capture_status' => 'RELEASING'], 'お申込みはお受けできませんでした。代金はいただきません。'],
    ]);
});

describe('時間切れ（EXPIRED）', function (): void {
    it('「時間切れです」と補足の ⓘ を出し、中身と受取番号と試験の文を出さない', function (bool $livemode): void {
        $seed = guestOrderSeed(['status' => 'EXPIRED', 'livemode' => $livemode]);

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<span class="state state--fixed">時間切れ</span>',
                '<span class="sr">時間切れのこと</span>',
                '決済の画面は 10 分で閉じます。お金は動いていません。',
                '<p class="g-big">時間切れです</p>',
            ], false)
            ->assertDontSee('唐揚げ弁当')
            ->assertDontSee('受取番号')
            ->assertDontSee('x-data="orderStatus"', false)
            ->assertDontSee('試験の注文です');
    })->with(['試験の鍵' => false]);
});

describe('受け付けられなかった支払い（受取番号の無い CANCELED）', function (): void {
    it('「お申込みはお受けできませんでした」の文・返金の額・返金の状態を出す', function (string $refundStatus, string $label, string $class): void {
        $seed = guestOrderSeed(['status' => 'CANCELED', 'refund_status' => $refundStatus]);

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<span class="state state--fixed">お受けできませんでした</span>',
                '<p class="g-big">お申込みはお受けできませんでした。代金は直ちにお支払いのカードに返金します</p>',
                '<dt>返金</dt><dd class="num">2,000 円</dd>',
                '<dt>返金の状態</dt><dd><span class="state '.$class.'">'.$label.'</span></dd>',
            ], false)
            ->assertDontSee('受取番号')
            ->assertDontSee('取消済み')
            ->assertDontSee('唐揚げ弁当')
            ->assertDontSee('試験の注文です');
    })->with([
        '返金の手続き中' => ['PENDING', '返金の手続き中', 'state--fixed'],
    ]);
});

describe('別の人の注文', function (): void {
    it('トークンの注文だけを出し、同じ現場の別の店の注文・別の現場の注文の中身を出さない', function (): void {
        $mine = guestOrderSeed(guestOrderPaid());
        $other = guestOrderSeed(
            guestOrderPaid(['receipt_no' => 7, 'receipt_code' => 'A', 'receipt_seq' => 123]),
            kitchenName: 'べつの弁当',
            siteName: '別の現場',
            lines: [['のり弁当', 480, 3]],
        );

        guestOrderGet($mine['token'])
            ->assertOk()
            ->assertSee('福島 庁舎改修現場・おんたけ弁当')
            ->assertSee('<b>No.0012</b>', false)
            ->assertDontSee('べつの弁当')
            ->assertDontSee('別の現場')
            ->assertDontSee('のり弁当')
            ->assertDontSee('<b>A-0123</b>', false)
            ->assertDontSee('1,440');

        guestOrderGet($other['token'])
            ->assertOk()
            ->assertSee('別の現場・べつの弁当')
            ->assertSee('のり弁当')
            ->assertSee('<b>A-0123</b>', false)
            ->assertDontSee('おんたけ弁当')
            ->assertDontSee('唐揚げ弁当');
    });

    it('オーナーがログインしていても、店の文脈で絞らずにトークンの注文を出す（別の店のオーナーの文脈で引き直さない）', function (): void {
        $seed = guestOrderSeed(guestOrderPaid());
        $owner = KitchenAccount::factory()->create(['kitchen_id' => Kitchen::factory()->create()->id]);
        test()->actingAs($owner, 'kitchen');

        guestOrderGet($seed['token'])->assertOk()->assertSee('<b>No.0012</b>', false);
        guestOrderStatusGet($seed['token'])->assertOk()->assertExactJson(['data' => ['status' => 'PAID']]);
    });

    it('現場・QR・店を止めても完了画面は開ける（D-42 の 1）。消した店の注文も開ける', function (): void {
        $seed = guestOrderSeed(guestOrderPaid());
        $seed['site']->forceFill(['stopped_at' => now()])->save();
        SiteQr::query()->where('site_id', $seed['site']->id)->update(['token_hash' => null]);
        StateWrites::run(fn () => $seed['kitchen']->forceFill(['status' => KitchenStatus::Suspended, 'suspended_at' => now()])->save());
        StateWrites::run(fn () => $seed['kitchen']->delete());

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSee('福島 庁舎改修現場・おんたけ弁当')
            ->assertSee('<b>No.0012</b>', false);
    });
});

describe('一律 404', function (): void {
    it('200 日を過ぎて消したトークン・QR のトークンは、どの route にも当たらない道と同じ本文の 404', function (Closure $break): void {
        $seed = guestOrderSeed(guestOrderPaid());
        $expected = (string) test()->get('/__guest-order/no-such-page')->assertNotFound()->getContent();

        $token = $break($seed);

        foreach (['/g/order/'.$token, '/g/order/'.$token.'/status'] as $uri) {
            $response = test()->get($uri)->assertNotFound();

            expect((string) $response->getContent())->toBe($expected)
                ->and((string) $response->getContent())->not->toContain('おんたけ弁当')
                ->not->toContain('福島 庁舎改修現場');
        }
    })->with([
        // 200 日を過ぎたトークン（S-3 が NULL にする・§10-5）
        '消したトークン' => [function (array $seed): string {
            DB::table('orders')->where('id', $seed['orderId'])->update(['access_token_hash' => null]);

            return $seed['token'];
        }],
        // QR のトークンでは開けない（完了画面のトークンだけ）
        'QR のトークン' => [function (array $seed): string {
            $qrToken = Tokens::generate();
            SiteQr::query()->where('site_id', $seed['site']->id)->update(['token_hash' => app(Tokens::class)->hash($qrToken)]);

            return $qrToken;
        }],
    ]);
});

describe('読み直しの JSON', function (): void {
    it('形は {"data": {"status": …}} だけで、受取番号・金額・明細・トークンを出さない', function (array $order, string $status): void {
        $seed = guestOrderSeed($order);

        guestOrderStatusGet($seed['token'])
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['data' => ['status' => $status]]);
    })->with([
        '支払い済み' => [guestOrderPaid(), 'PAID'],
    ]);
});

describe('レート制限', function (): void {
    it('完了画面のトークンごとに数える（画面と JSON・IP が違っても同じ数えに入る）', function (): void {
        config(['hirutasu.rate_limits.guest_order' => 3, 'hirutasu.rate_limits.anon_ip' => 100]);
        $seed = guestOrderSeed();

        guestOrderGet($seed['token'], '203.0.113.1')->assertOk();
        guestOrderStatusGet($seed['token'], '203.0.113.2')->assertOk();
        guestOrderGet($seed['token'], '203.0.113.3')->assertOk();

        guestOrderStatusGet($seed['token'], '203.0.113.4')->assertStatus(429);
        guestOrderGet($seed['token'], '203.0.113.4')->assertStatus(429);
        // 別の注文の数えは別
        guestOrderGet(guestOrderSeed()['token'], '203.0.113.4')->assertOk();
    });
});
