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
use Dom\HTMLDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| 注文者の完了画面（G-02・/g/order/{token}）と読み直しの JSON（/g/order/{token}/status）を HTTP で確かめる（設計書 §6-3 G-4・
| §13-2・§13-3・M3 の計画 PR-10a）。ログインしない。
| 状態ごとの出し分け（確認中・支払い済み・試験の注文・時間切れ・受け付けられなかった支払い）・別の人の注文が出ない・
| 悪いトークンで一律 404・JSON の形・X-Robots-Tag・レート制限（IP かログインした人 → 完了画面のトークン・表を引く前）・灰色の字を見る。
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

/** 支払い済み（受取番号 12・JST 2026-12-02 10:31 に支払い） */
function guestOrderPaid(array $extra = []): array
{
    return ['status' => 'PAID', 'receipt_no' => 12, 'paid_at' => '2026-12-02 01:31:00.000000', ...$extra];
}

function guestOrderGet(string $token, string $ip = '203.0.113.10'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->get('/g/order/'.$token);
}

function guestOrderStatusGet(string $token, string $ip = '203.0.113.10'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->getJson('/g/order/'.$token.'/status');
}

/**
 * app.css の規則のうち、ページで使う class を含む物の color の値。注釈は外して見る（GuestEntryTest と同じ見方）。
 *
 * @return list<string> 「セレクタ => 値」
 */
function guestOrderTextColors(string $html): array
{
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $classes = [];

    foreach ($dom->querySelectorAll('[class]') as $element) {
        foreach (preg_split('/\s+/', trim((string) $element->getAttribute('class'))) ?: [] as $class) {
            $classes[$class] = true;
        }
    }

    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(public_path('css/app.css')));
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);

    $colors = [];

    foreach ($rules as [, $selector, $body]) {
        preg_match_all('/\.([\w-]+)/', $selector, $used);

        if (array_intersect($used[1], array_keys($classes)) === []) {
            continue;
        }

        preg_match_all('/(?<![\w-])color\s*:\s*([^;]+)/', $body, $values);

        foreach ($values[1] as $value) {
            $colors[] = trim($selector).' => '.strtolower(trim($value));
        }
    }

    return $colors;
}

describe('確認中（PENDING）', function (): void {
    it('確認中の字・お届けの日・中身・合計を出し、読み直しの JSON の URL を orderStatus に渡す', function (): void {
        config(['hirutasu.launched' => false]);
        $seed = guestOrderSeed();

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSee('<title>ご注文｜昼タス</title>', false)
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
                '<span class="day">12/3（木）</span>',
                '午前中にお届け',
                '唐揚げ弁当', '1,300 円', '2<span class="unit">食</span>',
                '焼き鮭弁当', '700 円', '1<span class="unit">食</span>',
                '<b class="num">2,000</b>',
                'href="'.route('public.guest.legal').'">特定商取引法に基づく表記</a>',
                'href="'.route('public.guest.privacy').'">プライバシー</a>',
            ], false)
            ->assertDontSee('受取番号')
            ->assertDontSee('試験の注文です');
    });

    it('販売を始めた後は試験中の帯を出さず、トークンの URL なので <meta> と X-Robots-Tag の noindex は付け続ける', function (): void {
        config(['hirutasu.launched' => true]);
        $seed = guestOrderSeed();

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSee('<h1>ご注文</h1>', false)
            ->assertDontSee('g-trial', false)
            ->assertDontSee('試験中')
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertHeader('X-Robots-Tag', 'noindex');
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
                '<span>No.</span><b>12</b>',
                '<span class="day">12/3（木）</span>',
                '唐揚げ弁当',
                '焼き鮭弁当',
                '<b class="num">2,000</b>',
            ], false)
            ->assertDontSee('x-data="orderStatus"', false)
            ->assertDontSee('http-equiv="refresh"', false)
            ->assertDontSee('確認中')
            ->assertDontSee('試験の注文です');
    });

    it('試験の注文（livemode=false）には「試験の注文です（お金は動いていません）」を出す（計画 A-7）', function (): void {
        $seed = guestOrderSeed(guestOrderPaid(['livemode' => false]));

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<span>No.</span><b>12</b>',
                '<b class="num">2,000</b>',
                '<span class="grow">試験の注文です（お金は動いていません）</span>',
            ], false);
    });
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
    })->with(['本番の鍵' => true, '試験の鍵' => false]);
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
        '返金済み' => ['SUCCEEDED', '返金済み', 'state--fixed'],
        '返金できていません' => ['FAILED', '返金できていません', 'state--alert'],
    ]);

    it('試験の注文には試験の文も出す', function (): void {
        $seed = guestOrderSeed(['status' => 'CANCELED', 'refund_status' => 'PENDING', 'livemode' => false]);

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSeeInOrder(['お申込みはお受けできませんでした', '試験の注文です（お金は動いていません）']);
    });

    it('受取番号のある CANCELED（受けた後の取消）は「取消済み」で、受け付けられなかった文を出さない', function (): void {
        $seed = guestOrderSeed(['status' => 'CANCELED', 'receipt_no' => 3, 'paid_at' => '2026-12-02 01:31:00.000000', 'refund_status' => 'SUCCEEDED']);

        guestOrderGet($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<span class="state state--fixed">取消済み</span>',
                '<dt>返金</dt><dd class="num">2,000 円（全額）</dd>',
                '<span class="state state--fixed">返金済み</span>',
            ], false)
            ->assertDontSee('お受けできませんでした')
            // 受取番号の見せ場は出さない（承諾の通知の「受取番号」の行は残す・PR-10b の OrderReceiptTest）
            ->assertDontSee('class="g-pickup"', false);
    });
});

describe('別の人の注文', function (): void {
    it('トークンの注文だけを出し、同じ現場の別の店の注文・別の現場の注文の中身を出さない', function (): void {
        $mine = guestOrderSeed(guestOrderPaid());
        $other = guestOrderSeed(
            guestOrderPaid(['receipt_no' => 7]),
            kitchenName: 'べつの弁当',
            siteName: '別の現場',
            lines: [['のり弁当', 480, 3]],
        );

        guestOrderGet($mine['token'])
            ->assertOk()
            ->assertSee('福島 庁舎改修現場・おんたけ弁当')
            ->assertSee('<b>12</b>', false)
            ->assertDontSee('べつの弁当')
            ->assertDontSee('別の現場')
            ->assertDontSee('のり弁当')
            ->assertDontSee('<b>7</b>', false)
            ->assertDontSee('1,440');

        guestOrderGet($other['token'])
            ->assertOk()
            ->assertSee('別の現場・べつの弁当')
            ->assertSee('のり弁当')
            ->assertSee('<b>7</b>', false)
            ->assertDontSee('おんたけ弁当')
            ->assertDontSee('唐揚げ弁当');
    });

    it('オーナーがログインしていても、店の文脈で絞らずにトークンの注文を出す（別の店のオーナーの文脈で引き直さない）', function (): void {
        $seed = guestOrderSeed(guestOrderPaid());
        $owner = KitchenAccount::factory()->create(['kitchen_id' => Kitchen::factory()->create()->id]);
        test()->actingAs($owner, 'kitchen');

        guestOrderGet($seed['token'])->assertOk()->assertSee('<b>12</b>', false);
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
            ->assertSee('<b>12</b>', false);
    });
});

describe('一律 404', function (): void {
    it('知らないトークン・形の違うトークン・200 日を過ぎて消したトークンは、どの route にも当たらない道と同じ本文の 404', function (Closure $break): void {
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
        '知らないトークン' => [fn (array $seed): string => Tokens::generate()],
        '形の違うトークン（31 字）' => [fn (array $seed): string => substr($seed['token'], 0, 31)],
        '形の違うトークン（33 字）' => [fn (array $seed): string => $seed['token'].'A'],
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

    it('読み直しの JSON も、JSON で聞いた悪いトークンは 404（中身を出さない）', function (): void {
        guestOrderSeed();

        guestOrderStatusGet(Tokens::generate())
            ->assertNotFound()
            ->assertJsonMissingPath('data');
    });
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
        '確認中' => [[], 'PENDING'],
        '支払い済み' => [guestOrderPaid(), 'PAID'],
        '時間切れ' => [['status' => 'EXPIRED'], 'EXPIRED'],
        '受け付けられなかった' => [['status' => 'CANCELED', 'refund_status' => 'PENDING'], 'CANCELED'],
    ]);

    it('動的な返事なので、キャッシュに残させない', function (): void {
        $seed = guestOrderSeed();

        expect((string) guestOrderStatusGet($seed['token'])->headers->get('Cache-Control'))->toContain('no-store');
        expect((string) guestOrderGet($seed['token'])->headers->get('Cache-Control'))->toContain('no-store');
    });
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

    it('でたらめなトークンは毎回別の数えになるので、IP で止まる', function (): void {
        config(['hirutasu.rate_limits.guest_order' => 100, 'hirutasu.rate_limits.anon_ip' => 3]);
        guestOrderSeed();

        for ($i = 0; $i < 3; $i++) {
            guestOrderGet(Tokens::generate())->assertNotFound();
        }

        guestOrderGet(Tokens::generate())->assertStatus(429);
        guestOrderGet(Tokens::generate(), '198.51.100.7')->assertNotFound();
    });

    it('止まった要求は表を引かない（レート制限は表を引く前）', function (): void {
        config(['hirutasu.rate_limits.guest_order' => 1, 'hirutasu.rate_limits.anon_ip' => 100]);
        $seed = guestOrderSeed();

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $tables = function () use (&$queries): array {
            return array_values(array_filter(
                $queries,
                fn (string $sql): bool => preg_match('/\b(orders|order_lines|service_days|kitchens)\b/', $sql) === 1,
            ));
        };

        guestOrderGet($seed['token'])->assertOk();
        expect($tables())->not->toBe([]);

        $queries = [];
        guestOrderStatusGet($seed['token'])->assertStatus(429);

        expect($tables())->toBe([]);
    });

    it('画面・JSON・取消は anon_ip・user を先に、guest_order を後に付ける', function (string $name): void {
        $route = Route::getRoutes()->getByName($name);

        expect($route?->gatherMiddleware())->toBe(['web', 'throttle:anon_ip', 'throttle:user', 'throttle:guest_order']);
    })->with(['画面' => 'public.guest.order', 'JSON' => 'public.guest.order.status', '取消' => 'public.guest.order.cancel']);
});

describe('画面の決まり', function (): void {
    it('灰色の字が無い（style 属性が無く、使う class の字の色は灰でない色だけ）', function (array $order, bool $launched): void {
        config(['hirutasu.launched' => $launched]);
        $seed = guestOrderSeed($order);

        $html = (string) guestOrderGet($seed['token'])->assertOk()->getContent();

        $allowed = ['var(--text-1)', 'var(--text-2)', 'var(--text-3)', 'var(--key-900)', 'var(--key-1000)', 'var(--success)', 'var(--error)', 'var(--white)', 'var(--kakegami-ink)', 'inherit', 'currentcolor'];

        $colors = guestOrderTextColors($html);

        expect($html)->not->toMatch('/\sstyle\s*=/i')
            // 何も見ずに通らないように（下のリンクの色は必ず当たる）
            ->and($colors)->toContain('.g-foot a => var(--key-900)');

        foreach ($colors as $color) {
            expect(in_array(explode(' => ', $color)[1], $allowed, true))->toBeTrue($color);
        }
    })->with([
        '確認中・トライアル' => [[], false],
        '支払い済み・販売の後' => [guestOrderPaid(), true],
        '試験の注文' => [guestOrderPaid(['livemode' => false]), false],
        '時間切れ' => [['status' => 'EXPIRED'], false],
        '受け付けられなかった' => [['status' => 'CANCELED', 'refund_status' => 'FAILED'], false],
    ]);

    it('完了画面だけの部品（受取番号・支払った時刻）は app.css の PR-10a の区画に形がある', function (): void {
        $seed = guestOrderSeed(guestOrderPaid());

        $html = (string) guestOrderGet($seed['token'])->assertOk()->getContent();
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(public_path('css/app.css')));

        expect($html)->toContain('class="g-pickup"')
            ->and($html)->toContain('g-when')
            ->and($css)->toMatch('/(?:^|\})\s*\.g-pickup\s*\{[^}]*display\s*:\s*flex/')
            ->and($css)->toMatch('/(?:^|\})\s*\.g-pickup \.hero-num span\s*\{[^}]*font-size/')
            ->and($css)->toMatch('/(?:^|\})\s*\.g-when\s*\{[^}]*font-size/');
    });

    it('読み直しの 1 回は時間で打ち切り、打ち切った回も数えて次へ進む（弱い電波で止まらない・§13-3）', function (): void {
        $js = (string) file_get_contents(public_path('js/app.js'));
        $start = strpos($js, "Alpine.data('orderStatus'");
        expect($start)->not->toBeFalse();
        $block = substr($js, (int) $start);

        expect($js)->toMatch('/const STATUS_FETCH_TIMEOUT_MS = \d+;/')
            ->and($block)->toContain('const controller = new AbortController();')
            ->and($block)->toContain('window.setTimeout(() => controller.abort(), STATUS_FETCH_TIMEOUT_MS)')
            ->and($block)->toContain('signal: controller.signal')
            ->and($block)->toMatch('/finally \{\s*window\.clearTimeout\(abortTimer\);\s*\}\s*this\.schedule\(index \+ 1\);/')
            // AbortSignal.timeout は古い端末に無く、呼ぶと毎回 catch に落ちて読み直しが効かなくなる（注釈は外して見る）
            ->and((string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $js))->not->toContain('AbortSignal.timeout');

        // 打ち切りの時間は、いちばん長い間隔（10 秒）より短い（次の回と重ならない）
        preg_match('/const STATUS_FETCH_TIMEOUT_MS = (\d+);/', $js, $timeout);
        expect((int) $timeout[1])->toBeGreaterThan(0)->toBeLessThan(10000);
    });
});
