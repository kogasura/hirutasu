<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\DailyMenu;
use App\Models\Kitchen;
use App\Models\KitchenClosure;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| 注文者のメニュー（G-01 の中身・設計書 §13-2・§6-5・M3 の計画 PR-7b）を HTTP で確かめる。ログインしない。
| 受付中のお弁当の日（近い順に 5 件・選ぶ日・受付終了の境目・休業日・作り済みの日・別の店の日・曜日を外した後の注文のある日・日が無いとき）・
| 品目（別の店・休み・消した品目・日替わりの枠の印を見ない）・売値（店の価格＋加算額）・写真・申込みの内容を見る。
| 時刻は 2026-12-02（水）10:28（JST）に止める（見本の場面）。営業する曜日は既定の月〜金。
*/

/** 見本の場面の今（JST の 2026-12-02 10:28） */
const GUEST_MENU_NOW = '2026-12-02 01:28:00';

/**
 * 掲載中の店・現場・QR・今効く売り手の版を置き、QR のトークンを返す。
 *
 * @return array{token: string, site: Site, kitchen: Kitchen, seller: Seller}
 */
function guestMenuSeed(int $markup = 0): array
{
    $kitchen = Kitchen::factory()->create([
        'name' => 'おんたけ弁当',
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create(['name' => '福島 庁舎改修現場', 'markup' => $markup]);
    $token = Tokens::generate();
    SiteQr::factory()->create([
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'token_hash' => app(Tokens::class)->hash($token),
    ]);
    $seller = Seller::factory()->create(['trade_name' => 'ひるたす', 'valid_from' => now()->subDay()]);

    return ['token' => $token, 'site' => $site, 'kitchen' => $kitchen, 'seller' => $seller];
}

/**
 * 店の品目を 1 つ作る。
 *
 * @param  array<string, mixed>  $attributes
 */
function guestMenuItem(Kitchen $kitchen, array $attributes = []): MenuItem
{
    return MenuItem::factory()->create(['kitchen_id' => $kitchen->id, ...$attributes]);
}

/**
 * 作り済みのお弁当の日を DB に直に足し、id を返す（factory はまだ無い）。
 */
function guestMenuServiceDay(Kitchen $kitchen, string $date, string $cutoffUtc, string $status = 'OPEN'): int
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
 * お弁当の日に status の注文を 1 件、DB に直に足す（factory はまだ無い）。品目を渡せば、その数の明細も足す。
 * 売り手は guestMenuSeed で置いた版を使う（新しい版を作ると、今効く版が変わる）。
 */
function guestMenuOrder(Kitchen $kitchen, int $serviceDayId, string $status, Seller $seller, ?MenuItem $item = null, int $quantity = 1, string $holdExpiresAt = '2026-12-01 01:10:00.000000'): void
{
    $site = Site::factory()->create();
    // orders の (site_id, kitchen_id) は site_qrs を指す（外部キー）
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    // PAID と、PAID から取り消した CANCELED は受取番号を持つ（CHECK）
    $receiptNo = in_array($status, ['PAID', 'CANCELED'], true)
        ? ((int) DB::table('orders')->where('service_day_id', $serviceDayId)->max('receipt_no')) + 1
        : null;

    $orderId = DB::table('orders')->insertGetId([
        'service_day_id' => $serviceDayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => $status,
        'receipt_no' => $receiptNo,
        'paid_at' => $status === 'PAID' ? '2026-12-01 01:00:00.000000' : null,
        'hold_expires_at' => $holdExpiresAt,
        'livemode' => false,
        'amount' => 650,
        'site_name_snapshot' => $site->name,
        'site_prefecture_snapshot' => $site->prefecture,
        'site_address_snapshot' => $site->address,
        'seller_id' => $seller->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'access_token_hash' => hash('sha256', Str::random(16)),
        'notice_consent_version' => '2026-11-01',
        'created_at' => '2026-12-01 01:00:00.000000',
        'updated_at' => '2026-12-01 01:00:00.000000',
    ]);

    if ($item !== null) {
        DB::table('order_lines')->insert([
            'order_id' => $orderId,
            'menu_item_id' => $item->id,
            'name' => $item->name,
            'unit_price' => $item->unit_price,
            'sale_price' => $item->unit_price,
            'tax_category' => 'REDUCED',
            'tax_rate' => 8,
            'quantity' => $quantity,
            'created_at' => '2026-12-01 01:00:00.000000',
        ]);
    }
}

function guestMenuGet(string $token, string $query = ''): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->get('/g/'.$token.$query);
}

/**
 * 応答の HTML を DOM に読む（1 つのテストで 1 回）。
 */
function guestMenuDom(TestResponse $response): HTMLDocument
{
    return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
}

/**
 * 画面の要素を CSS のセレクタで引き、字（前後の空白を除く）を並べる。
 *
 * @return list<string>
 */
function guestMenuTexts(HTMLDocument $dom, string $selector): array
{
    $texts = [];

    foreach ($dom->querySelectorAll($selector) as $element) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $element->textContent));
    }

    return $texts;
}

/**
 * 画面の要素を CSS のセレクタで引き、属性の値を並べる。
 *
 * @return list<string|null>
 */
function guestMenuAttributes(HTMLDocument $dom, string $selector, string $attribute): array
{
    $values = [];

    foreach ($dom->querySelectorAll($selector) as $element) {
        $values[] = $element->getAttribute($attribute);
    }

    return $values;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(GUEST_MENU_NOW, 'UTC'));
});

describe('お弁当の日', function (): void {
    it('受付中の日を近い順に 5 件、リンク（同じパスの ?date=）で出し、近い日を選ぶ', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当']);

        $response = guestMenuGet($seed['token'])->assertOk();
        $dom = guestMenuDom($response);

        expect(guestMenuTexts($dom, '.g-days a'))->toBe(['12/3（木）', '12/4（金）', '12/7（月）', '12/8（火）', '12/9（水）'])
            ->and(guestMenuAttributes($dom, '.g-days a', 'href'))->toBe([
                '?date=2026-12-03', '?date=2026-12-04', '?date=2026-12-07', '?date=2026-12-08', '?date=2026-12-09',
            ])
            ->and(guestMenuAttributes($dom, '.g-days a', 'aria-current'))->toBe(['date', null, null, null, null])
            ->and(implode('', guestMenuTexts($dom, '.k-day__when, .k-day__date')))->toBe('明日のお弁当12/3（木）')
            ->and(guestMenuTexts($dom, '.g-terms > div'))->toBe(['受付終了12/2（水）11:45', '取消の期限（全額を返金）12/2（水）12:00']);

        // トークンを画面に出さない
        $response->assertDontSee($seed['token'], false);
    });

    it('?date= で受付中の日を選ぶ。受付中でない日は近い日にする', function (string $query, string $current, string $dayCard): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);

        $dom = guestMenuDom(guestMenuGet($seed['token'], $query)->assertOk());

        expect(guestMenuTexts($dom, '.g-days a[aria-current="date"]'))->toBe([$current])
            ->and(implode('', guestMenuTexts($dom, '.k-day__when, .k-day__date')))->toBe($dayCard);
    })->with([
        '受付中の日' => ['?date=2026-12-04', '12/4（金）', 'あさってのお弁当12/4（金）'],
        '営業しない土曜' => ['?date=2026-12-05', '12/3（木）', '明日のお弁当12/3（木）'],
    ]);

    it('受付終了（締切の 15 分前）を過ぎた日は出さない。受付終了ちょうども締め側', function (string $nowUtc, string $first): void {
        $this->travelTo(CarbonImmutable::parse($nowUtc, 'UTC'));
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);

        $dom = guestMenuDom(guestMenuGet($seed['token'], '?date=2026-12-03')->assertOk());

        expect(guestMenuTexts($dom, '.g-days a')[0])->toBe($first)
            ->and(guestMenuTexts($dom, '.g-days a[aria-current="date"]'))->toBe([$first]);
    })->with([
        '受付終了の 1 秒前（11:44:59）' => ['2026-12-02 02:44:59', '12/3（木）'],
        '受付終了ちょうど（11:45）' => ['2026-12-02 02:45:00', '12/4（金）'],
    ]);

    it('休業日と、作り済みで OPEN でない日を除き、作り済みの日は行の締切を使う', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);
        KitchenClosure::factory()->create(['kitchen_id' => $seed['kitchen']->id, 'date' => '2026-12-04']);
        guestMenuServiceDay($seed['kitchen'], '2026-12-07', '2026-12-04 03:00:00', 'CLOSED');
        // 行に焼き込んだ締切（前日 11:00 JST）が正
        guestMenuServiceDay($seed['kitchen'], '2026-12-08', '2026-12-07 02:00:00');

        $dom = guestMenuDom(guestMenuGet($seed['token'], '?date=2026-12-08')->assertOk());

        expect(guestMenuTexts($dom, '.g-days a'))->toBe(['12/3（木）', '12/8（火）', '12/9（水）', '12/10（木）', '12/11（金）'])
            ->and(guestMenuTexts($dom, '.g-terms > div'))->toBe(['受付終了12/7（月）10:45', '取消の期限（全額を返金）12/7（月）11:00']);
    });

    it('別の店の休業日と作り済みの日は効かない', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);
        $other = Kitchen::factory()->create();
        KitchenClosure::factory()->create(['kitchen_id' => $other->id, 'date' => '2026-12-03']);
        guestMenuServiceDay($other, '2026-12-04', '2026-12-03 03:00:00', 'CLOSED');

        $dom = guestMenuDom(guestMenuGet($seed['token'])->assertOk());

        expect(guestMenuTexts($dom, '.g-days a'))->toBe(['12/3（木）', '12/4（金）', '12/7（月）', '12/8（火）', '12/9（水）']);
    });

    it('営業する曜日を外した後も、PAID の注文がある日は受付を続け、CANCELED だけなら続けない（:dataset）', function (string $status, bool $shown): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);
        // 12-05 は土曜（月〜金の店では営業しない曜日）。行と注文は曜日を外す前にできた形
        $dayId = guestMenuServiceDay($seed['kitchen'], '2026-12-05', '2026-12-04 03:00:00');
        guestMenuOrder($seed['kitchen'], $dayId, 'EXPIRED', $seed['seller']);
        guestMenuOrder($seed['kitchen'], $dayId, $status, $seed['seller']);

        $dom = guestMenuDom(guestMenuGet($seed['token'], '?date=2026-12-05')->assertOk());

        expect(guestMenuTexts($dom, '.g-days a'))->toBe($shown
            ? ['12/3（木）', '12/4（金）', '12/5（土）', '12/7（月）', '12/8（火）']
            : ['12/3（木）', '12/4（金）', '12/7（月）', '12/8（火）', '12/9（水）'])
            ->and(implode('', guestMenuTexts($dom, '.k-day__when, .k-day__date')))->toBe($shown ? 'お弁当の日12/5（土）' : '明日のお弁当12/3（木）');
    })->with([
        'PAID' => ['PAID', true],
        'CANCELED' => ['CANCELED', false],
    ]);

    it('受付中の日が無ければ、空の画面にし、品目と申込みの内容を出さない', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当']);
        StateWrites::run(fn () => $seed['kitchen']->forceFill(['business_weekdays' => 0])->save());

        guestMenuGet($seed['token'])
            ->assertOk()
            ->assertSee('<p class="g-big">いま受け付けているお弁当の日はありません</p>', false)
            ->assertDontSee('g-days', false)
            ->assertDontSee('唐揚げ弁当')
            ->assertDontSee('申込みの内容')
            ->assertSee('特定商取引法に基づく表記');
    });
});

describe('品目', function (): void {
    it('その店の休みでない品目だけを並び順に出し、別の店・休み・消した品目は出さない', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen'], ['name' => '焼き鮭弁当', 'sort_order' => 2]);
        guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'sort_order' => 1]);
        guestMenuItem($seed['kitchen'], ['name' => '休みの弁当', 'is_resting' => true]);
        guestMenuItem($seed['kitchen'], ['name' => '消した弁当'])->delete();
        $other = Kitchen::factory()->create(['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto, 'published_at' => now()]);
        guestMenuItem($other, ['name' => '別の店の弁当']);

        $response = guestMenuGet($seed['token'])->assertOk();
        $dom = guestMenuDom($response);

        expect(guestMenuTexts($dom, '.g-item-name'))->toBe(['唐揚げ弁当', '焼き鮭弁当'])
            ->and((string) $response->getContent())->not->toContain('休みの弁当')
            ->not->toContain('消した弁当')
            ->not->toContain('別の店の弁当');
    });

    it('日替わりの枠の印（is_daily）は見ず、ふつうの品目として品目の名前でどの日にも出す（残った日替わりの品名は見ない・D-53）', function (): void {
        $seed = guestMenuSeed();
        $daily = guestMenuItem($seed['kitchen'], ['name' => '日替わり A', 'is_daily' => true, 'unit_price' => 700, 'sort_order' => 1]);
        guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'unit_price' => 650, 'sort_order' => 2]);
        // 日替わりをなくす前に入れた品名（表は残す）
        DailyMenu::factory()->forItem($daily)->create(['service_date' => '2026-12-03', 'name' => '朴葉みそ弁当']);

        foreach (['?date=2026-12-03', '?date=2026-12-04'] as $query) {
            $response = guestMenuGet($seed['token'], $query)->assertOk();
            $dom = guestMenuDom($response);

            expect(guestMenuTexts($dom, '.g-item-name'))->toBe(['日替わり A', '唐揚げ弁当'])
                ->and(guestMenuTexts($dom, '.g-price'))->toBe(['700 円', '650 円'])
                ->and((string) $response->getContent())->not->toContain('朴葉みそ弁当');
        }
    });

    it('売値は店の価格＋現場の加算額', function (int $markup, string $price): void {
        $seed = guestMenuSeed($markup);
        guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'unit_price' => 650]);

        $dom = guestMenuDom(guestMenuGet($seed['token'])->assertOk());

        expect(guestMenuTexts($dom, '.g-price'))->toBe([$price.' 円'])
            ->and(guestMenuAttributes($dom, '.g-items > li', 'data-price'))->toBe([str_replace(',', '', $price)]);
    })->with([
        '加算額 50' => [50, '700'],
    ]);

    it('写真は止めていない写真だけを配信の URL で出し、無い品目は枠だけ', function (): void {
        $seed = guestMenuSeed();
        $withPhoto = guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'sort_order' => 1]);
        $disabled = guestMenuItem($seed['kitchen'], ['name' => '焼き鮭弁当', 'sort_order' => 2]);
        guestMenuItem($seed['kitchen'], ['name' => '生姜焼き弁当', 'sort_order' => 3]);
        $image = MenuItemImage::factory()->forItem($withPhoto)->create();
        $stopped = MenuItemImage::factory()->forItem($disabled)->create(['disabled_at' => now()]);

        $response = guestMenuGet($seed['token'])->assertOk();
        $dom = guestMenuDom($response);

        expect(guestMenuAttributes($dom, '.g-items img.photo', 'src'))->toBe([route('public.photo.small', ['token' => $image->public_key])])
            ->and(guestMenuAttributes($dom, '.g-items img.photo', 'alt'))->toBe([''])
            ->and($response->getContent())->not->toContain($stopped->public_key)
            ->and(guestMenuAttributes($dom, '.g-items span.photo', 'aria-hidden'))->toBe(['true', 'true']);
    });
});

describe('キャンペーンの帯（D-114）', function (): void {
    it('出すと決めた現場だけ、終わりの日（JST）まで帯を出す。値段の比べは書かない（:dataset）', function (bool $on, ?string $endsOn, array $expected): void {
        $seed = guestMenuSeed(300);
        $seed['site']->forceFill(['campaign_on' => $on, 'campaign_ends_on' => $endsOn])->save();
        guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'unit_price' => 650]);

        $dom = guestMenuDom(guestMenuGet($seed['token'])->assertOk());

        expect(guestMenuTexts($dom, '.g-campaign'))->toBe($expected)
            ->and(guestMenuTexts($dom, '.g-price'))->toBe(['950 円']);
    })->with([
        '出さない現場' => [false, null, []],
        '終わりの日なし' => [true, null, ['ただいまキャンペーン価格です']],
        '終わりの日が今日' => [true, '2026-12-02', ['ただいまキャンペーン価格です（12月2日まで）']],
        '終わりの日が昨日' => [true, '2026-12-01', []],
    ]);

    it('終わりの日は JST の日で比べる（UTC ではまだ前の日の間も、JST で過ぎていれば出さない）', function (): void {
        // JST の 12/2 0:30。UTC ではまだ 12/1
        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $seed = guestMenuSeed();
        $seed['site']->forceFill(['campaign_on' => true, 'campaign_ends_on' => '2026-12-01'])->save();
        guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当']);

        $dom = guestMenuDom(guestMenuGet($seed['token'])->assertOk());

        expect(guestMenuTexts($dom, '.g-price'))->toHaveCount(1)
            ->and(guestMenuTexts($dom, '.g-campaign'))->toBe([]);
    });

    it('品目を出さない画面には帯を出さない', function (): void {
        $seed = guestMenuSeed();
        $seed['site']->forceFill(['campaign_on' => true])->save();

        guestMenuGet($seed['token'])->assertOk()->assertDontSee('キャンペーン');
    });
});

describe('品目ごとの 1 日の上限（D-65）', function (): void {
    it('選んだ日の残りが 5 個以下なら「残り N 個」の札を出し、数の欄の最大を残りにする。6 個以上と上限なしは札を出さない（:dataset）', function (?int $limit, int $paid, array $stock, string $max): void {
        $seed = guestMenuSeed();
        $item = guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'daily_limit' => $limit]);
        if ($paid > 0) {
            // 数えるのは選んだ日（12/3）だけ。別の日（12/4）の注文は数えない
            guestMenuOrder($seed['kitchen'], guestMenuServiceDay($seed['kitchen'], '2026-12-03', '2026-12-02 03:00:00'), 'PAID', $seed['seller'], $item, $paid);
            guestMenuOrder($seed['kitchen'], guestMenuServiceDay($seed['kitchen'], '2026-12-04', '2026-12-03 03:00:00'), 'PAID', $seed['seller'], $item, 50);
        }

        $dom = guestMenuDom(guestMenuGet($seed['token'], '?date=2026-12-03')->assertOk());

        expect(guestMenuTexts($dom, '.g-items .g-stock'))->toBe($stock)
            ->and(guestMenuAttributes($dom, '.g-items > li', 'data-qty-max'))->toBe([$max])
            ->and(guestMenuAttributes($dom, '.g-qty-in', 'max'))->toBe([$max])
            ->and(guestMenuAttributes($dom, '.g-qty-in', 'disabled'))->toBe([null]);
    })->with([
        '上限 8・PAID 3 で残り 5（境）' => [8, 3, ['残り 5 個'], '5'],
        '上限 6・お弁当の日の行がまだ無い日は残り 6' => [6, 0, [], '6'],
        '上限なし' => [null, 0, [], '99'],
        '上限 300・残りが 99 より多くても最大は 99' => [300, 0, [], '99'],
    ]);

    it('期限の中の PENDING も数え、期限の切れた PENDING は数えない（注文の作成と同じ数え）', function (): void {
        $seed = guestMenuSeed();
        $item = guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'daily_limit' => 5]);
        $dayId = guestMenuServiceDay($seed['kitchen'], '2026-12-03', '2026-12-02 03:00:00');
        // 今は 01:28（UTC）
        guestMenuOrder($seed['kitchen'], $dayId, 'PENDING', $seed['seller'], $item, 2, '2026-12-02 01:30:00.000000');
        guestMenuOrder($seed['kitchen'], $dayId, 'PENDING', $seed['seller'], $item, 2, '2026-12-02 01:28:00.000000');

        $dom = guestMenuDom(guestMenuGet($seed['token'], '?date=2026-12-03')->assertOk());

        expect(guestMenuTexts($dom, '.g-items .g-stock'))->toBe(['残り 3 個'])
            ->and(guestMenuAttributes($dom, '.g-qty-in', 'max'))->toBe(['3']);
    });

    it('残り 0 は「売り切れ」の札を出し、数の欄を止めて送らない。全部の品目が売り切れの日も日の選択肢に出す', function (): void {
        $seed = guestMenuSeed();
        $item = guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'daily_limit' => 0]);

        // 前に打った数（断られて戻った画面）があっても、売り切れの欄は 0 にする
        $dom = guestMenuDom($this->withSession(['_old_input' => ['qty' => [$item->id => '2']]])
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->get('/g/'.$seed['token'].'?date=2026-12-03')
            ->assertOk());

        expect(guestMenuTexts($dom, '.g-items .g-stock'))->toBe(['売り切れ'])
            ->and(guestMenuAttributes($dom, '.g-qty-in', 'disabled'))->toBe([''])
            ->and(guestMenuAttributes($dom, '.g-qty-in', 'max'))->toBe(['0'])
            ->and(guestMenuAttributes($dom, '.g-qty-in', 'value'))->toBe(['0'])
            ->and(guestMenuAttributes($dom, '.g-qty-btn', 'aria-disabled'))->toBe(['true', 'true'])
            ->and(guestMenuTexts($dom, '.g-days a'))->toBe(['12/3（木）', '12/4（金）', '12/7（月）', '12/8（火）', '12/9（水）']);
    });
});

describe('申込みの内容', function (): void {
    it('品目×数・合計（税込・送料込み）・お届けだけを出す（D-76）', function (): void {
        $seed = guestMenuSeed();
        $karaage = guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'unit_price' => 650, 'sort_order' => 1]);
        $sake = guestMenuItem($seed['kitchen'], ['name' => '焼き鮭弁当', 'unit_price' => 700, 'sort_order' => 2]);

        $dom = guestMenuDom(guestMenuGet($seed['token'])->assertOk());

        expect(guestMenuTexts($dom, '.g-summary .section-label'))->toBe(['申込みの内容'])
            ->and(guestMenuTexts($dom, '.g-lines li'))->toBe(['まだ選んでいません', '唐揚げ弁当 × 00 円', '焼き鮭弁当 × 00 円'])
            // 選んでいない品目の行は隠しておき、端末の中で数を入れたら出す（orderLine）
            ->and(guestMenuAttributes($dom, '.g-lines li[x-data="orderLine"]', 'hidden'))->toBe(['', ''])
            ->and(guestMenuAttributes($dom, '.g-lines li[x-data="orderLine"]', 'data-item-id'))->toBe([(string) $karaage->id, (string) $sake->id])
            ->and(guestMenuTexts($dom, '.g-total'))->toBe(['合計0円（税込・送料込み）'])
            ->and(guestMenuTexts($dom, '.g-kv > div'))->toBe(['お届け12/3（木）の午前中・この現場']);

        // 法で出す文は ⓘ に入れない（地の字で出す・D-41）
        expect(guestMenuTexts($dom, 'details'))->toBe([]);
    });
});
