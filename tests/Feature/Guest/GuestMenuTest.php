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
| 受付中のお弁当の日（近い順に 5 件・受付終了を過ぎた日・休業日・作り済みの日・曜日を外した後の注文のある日・品目の無い日）・選ぶ日・品目（別の店・休み・日替わり・消した品目）・
| 売値（店の価格＋加算額）・写真・申込みの内容・承諾の文を見る（灰色の字が無いことは GuestEntryTest で同じ画面を見る）。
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
    $seller = Seller::factory()->create(['trade_name' => '昼タス', 'valid_from' => now()->subDay()]);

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
 * お弁当の日に status の注文を 1 件、DB に直に足す（factory はまだ無い）。
 * 売り手は guestMenuSeed で置いた版を使う（新しい版を作ると、今効く版が変わる）。
 */
function guestMenuOrder(Kitchen $kitchen, int $serviceDayId, string $status, Seller $seller): void
{
    $site = Site::factory()->create();
    // orders の (site_id, kitchen_id) は site_qrs を指す（外部キー）
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    // PAID と、PAID から取り消した CANCELED は受取番号を持つ（CHECK）
    $receiptNo = in_array($status, ['PAID', 'CANCELED'], true)
        ? ((int) DB::table('orders')->where('service_day_id', $serviceDayId)->max('receipt_no')) + 1
        : null;

    DB::table('orders')->insert([
        'service_day_id' => $serviceDayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => $status,
        'receipt_no' => $receiptNo,
        'paid_at' => $status === 'PAID' ? '2026-12-01 01:00:00.000000' : null,
        'hold_expires_at' => '2026-12-01 01:10:00.000000',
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
            ->and(guestMenuTexts($dom, '.kakegami'))->toBe(['12/3（木）明日'])
            ->and(guestMenuTexts($dom, '.g-terms > div'))->toBe(['受付終了12/2（水）11:45', '取消の期限12/2（水）12:00']);

        // トークンを画面に出さない
        $response->assertDontSee($seed['token'], false);
    });

    it('?date= で受付中の日を選ぶ。受付中でない日・形の違う字は近い日にする', function (string $query, string $current, string $kakegami): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);

        $dom = guestMenuDom(guestMenuGet($seed['token'], $query)->assertOk());

        expect(guestMenuTexts($dom, '.g-days a[aria-current="date"]'))->toBe([$current])
            ->and(guestMenuTexts($dom, '.kakegami'))->toBe([$kakegami]);
    })->with([
        '受付中の日' => ['?date=2026-12-04', '12/4（金）', '12/4（金）あさって'],
        '3 日より先（呼び方を出さない）' => ['?date=2026-12-08', '12/8（火）', '12/8（火）'],
        '営業しない土曜' => ['?date=2026-12-05', '12/3（木）', '12/3（木）明日'],
        '6 件目より先' => ['?date=2026-12-10', '12/3（木）', '12/3（木）明日'],
        '今日' => ['?date=2026-12-02', '12/3（木）', '12/3（木）明日'],
        '形の違う字' => ['?date=2026-12-4', '12/3（木）', '12/3（木）明日'],
        '配列' => ['?date[]=2026-12-04', '12/3（木）', '12/3（木）明日'],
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
        '締切の後（12:00）' => ['2026-12-02 03:00:00', '12/4（金）'],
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
            ->and(guestMenuTexts($dom, '.g-terms > div'))->toBe(['受付終了12/7（月）10:45', '取消の期限12/7（月）11:00']);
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

    it('営業する曜日を外した後も、PAID か PENDING の注文がある日だけ受付を続ける（:dataset）', function (string $status, bool $shown): void {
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
            ->and(guestMenuTexts($dom, '.kakegami'))->toBe([$shown ? '12/5（土）' : '12/3（木）明日']);
    })->with([
        'PAID' => ['PAID', true],
        'PENDING' => ['PENDING', true],
        'CANCELED' => ['CANCELED', false],
        'EXPIRED' => ['EXPIRED', false],
    ]);

    it('別の店の注文は、営業しない曜日の日を続ける理由にならない', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);
        guestMenuServiceDay($seed['kitchen'], '2026-12-05', '2026-12-04 03:00:00');
        $other = Kitchen::factory()->create();
        guestMenuOrder($other, guestMenuServiceDay($other, '2026-12-05', '2026-12-04 03:00:00'), 'PAID', $seed['seller']);

        $dom = guestMenuDom(guestMenuGet($seed['token'])->assertOk());

        expect(guestMenuTexts($dom, '.g-days a'))->toBe(['12/3（木）', '12/4（金）', '12/7（月）', '12/8（火）', '12/9（水）']);
    });

    it('品目の無い日は日の選択肢から外し、品目のある近い日を最初に開く', function (): void {
        $seed = guestMenuSeed();
        // 日替わりだけの店。品名は 12-04 と 12-08 だけ
        $daily = guestMenuItem($seed['kitchen'], ['is_daily' => true]);
        DailyMenu::factory()->forItem($daily)->create(['service_date' => '2026-12-04', 'name' => '生姜焼き弁当']);
        DailyMenu::factory()->forItem($daily)->create(['service_date' => '2026-12-08', 'name' => '朴葉みそ弁当']);

        $dom = guestMenuDom(guestMenuGet($seed['token'])->assertOk());

        expect(guestMenuTexts($dom, '.g-days a'))->toBe(['12/4（金）', '12/8（火）'])
            ->and(guestMenuAttributes($dom, '.g-days a', 'href'))->toBe(['?date=2026-12-04', '?date=2026-12-08'])
            ->and(guestMenuAttributes($dom, '.g-days a', 'aria-current'))->toBe(['date', null])
            ->and(guestMenuTexts($dom, '.kakegami'))->toBe(['12/4（金）あさって'])
            ->and(guestMenuTexts($dom, '.g-item-name'))->toBe(['生姜焼き弁当']);
    });

    it('?date= が受付中でない日・形の違う字なら、品目のある近い日を開く（:dataset）', function (string $query): void {
        $seed = guestMenuSeed();
        // 日替わりだけの店。いちばん近い受付中の日（12-03）には品名が無い
        $daily = guestMenuItem($seed['kitchen'], ['is_daily' => true]);
        DailyMenu::factory()->forItem($daily)->create(['service_date' => '2026-12-04', 'name' => '生姜焼き弁当']);
        DailyMenu::factory()->forItem($daily)->create(['service_date' => '2026-12-08', 'name' => '朴葉みそ弁当']);

        $dom = guestMenuDom(guestMenuGet($seed['token'], $query)->assertOk());

        expect(guestMenuTexts($dom, '.g-days a'))->toBe(['12/4（金）', '12/8（火）'])
            ->and(guestMenuAttributes($dom, '.g-days a', 'aria-current'))->toBe(['date', null])
            ->and(guestMenuTexts($dom, '.kakegami'))->toBe(['12/4（金）あさって'])
            ->and(guestMenuTexts($dom, '.g-item-name'))->toBe(['生姜焼き弁当']);
    })->with([
        '営業しない土曜' => ['?date=2026-12-05'],
        '今日' => ['?date=2026-12-02'],
        '形の違う字' => ['?date=2026-12-3'],
        '配列' => ['?date[]=2026-12-08'],
    ]);

    it('品目の無い受付中の日を直に開いたら、その日を空の画面で出し、選択肢には品目のある日だけを出す', function (): void {
        $seed = guestMenuSeed();
        $daily = guestMenuItem($seed['kitchen'], ['is_daily' => true]);
        DailyMenu::factory()->forItem($daily)->create(['service_date' => '2026-12-04', 'name' => '生姜焼き弁当']);

        $response = guestMenuGet($seed['token'], '?date=2026-12-03')->assertOk()
            ->assertSee('<p class="g-big">この日に頼めるお弁当はありません</p>', false)
            ->assertDontSee('申込みの内容')
            ->assertDontSee('x-data="orderForm"', false);
        $dom = guestMenuDom($response);

        expect(guestMenuTexts($dom, '.g-days a'))->toBe(['12/4（金）'])
            ->and(guestMenuAttributes($dom, '.g-days a', 'aria-current'))->toBe([null])
            ->and(guestMenuTexts($dom, '.kakegami'))->toBe(['12/3（木）明日'])
            ->and(guestMenuTexts($dom, '.g-terms > div'))->toBe(['受付終了12/2（水）11:45', '取消の期限12/2（水）12:00']);
    });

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

    it('日替わりの枠は、選んだ日の品名がある枠だけをその日の品名で出す（別の日・別の店の品名は見ない）', function (): void {
        $seed = guestMenuSeed();
        $daily = guestMenuItem($seed['kitchen'], ['name' => '日替わり A', 'is_daily' => true, 'unit_price' => 700, 'sort_order' => 1]);
        $empty = guestMenuItem($seed['kitchen'], ['name' => '日替わり B', 'is_daily' => true, 'sort_order' => 2]);
        DailyMenu::factory()->forItem($daily)->create(['service_date' => '2026-12-03', 'name' => '朴葉みそ弁当']);
        DailyMenu::factory()->forItem($daily)->create(['service_date' => '2026-12-04', 'name' => '生姜焼き弁当']);
        DailyMenu::factory()->forItem($empty)->create(['service_date' => '2026-12-04', 'name' => 'あさっての B']);
        // 別の店の日替わりの品名（同じ日）
        $other = Kitchen::factory()->create();
        $otherDaily = guestMenuItem($other, ['is_daily' => true]);
        DailyMenu::factory()->forItem($otherDaily)->create(['service_date' => '2026-12-03', 'name' => '別の店の日替わり']);

        $response = guestMenuGet($seed['token'], '?date=2026-12-03')->assertOk();
        $dom = guestMenuDom($response);

        expect(guestMenuTexts($dom, '.g-item-name'))->toBe(['朴葉みそ弁当'])
            ->and(guestMenuTexts($dom, '.g-price'))->toBe(['700 円'])
            ->and((string) $response->getContent())->not->toContain('日替わり A')
            ->not->toContain('日替わり B')
            ->not->toContain('生姜焼き弁当')
            ->not->toContain('別の店の日替わり');

        $nextDom = guestMenuDom(guestMenuGet($seed['token'], '?date=2026-12-04')->assertOk());

        expect(guestMenuTexts($nextDom, '.g-item-name'))->toBe(['生姜焼き弁当', 'あさっての B']);
    });

    it('売値は店の価格＋現場の加算額', function (int $markup, string $price): void {
        $seed = guestMenuSeed($markup);
        guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'unit_price' => 650]);

        $dom = guestMenuDom(guestMenuGet($seed['token'])->assertOk());

        expect(guestMenuTexts($dom, '.g-price'))->toBe([$price.' 円'])
            ->and(guestMenuAttributes($dom, '.g-items > li', 'data-price'))->toBe([str_replace(',', '', $price)]);
    })->with([
        '加算額 0' => [0, '650'],
        '加算額 50' => [50, '700'],
        '加算額 10,000' => [10000, '10,650'],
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

        expect(guestMenuAttributes($dom, '.g-items img.photo', 'src'))->toBe([route('public.photo', ['token' => $image->public_key])])
            ->and(guestMenuAttributes($dom, '.g-items img.photo', 'alt'))->toBe([''])
            ->and($response->getContent())->not->toContain($stopped->public_key)
            ->and(guestMenuAttributes($dom, '.g-items span.photo', 'aria-hidden'))->toBe(['true', 'true']);
    });

    it('品目の行に数量の −／＋ と 0〜99 の数の欄を出す（JS が無くても数を打てる）', function (): void {
        $seed = guestMenuSeed();
        $item = guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当']);

        $dom = guestMenuDom(guestMenuGet($seed['token'])->assertOk());

        expect(guestMenuAttributes($dom, '.g-qty-in', 'name'))->toBe(['qty['.$item->id.']'])
            ->and(guestMenuAttributes($dom, '.g-qty-in', 'min'))->toBe(['0'])
            ->and(guestMenuAttributes($dom, '.g-qty-in', 'max'))->toBe(['99'])
            ->and(guestMenuAttributes($dom, '.g-qty-in', 'value'))->toBe(['0'])
            ->and(guestMenuAttributes($dom, '.g-qty-btn', 'aria-label'))->toBe(['1 つ減らす', '1 つ増やす'])
            ->and(guestMenuAttributes($dom, '.g-qty-btn', 'type'))->toBe(['button', 'button'])
            // 0 のときは − を押せない形
            ->and(guestMenuAttributes($dom, '.g-qty-btn', 'aria-disabled'))->toBe(['true', null])
            ->and(guestMenuAttributes($dom, '.g-qty', 'aria-labelledby'))->toBe(['g-item-'.$item->id]);
    });

    it('どの受付中の日にも出す品目が無ければ、受付中の日が無いときと同じ空の画面にする', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen'], ['name' => '休みの弁当', 'is_resting' => true]);

        guestMenuGet($seed['token'])
            ->assertOk()
            ->assertSee('<p class="g-big">いま受け付けているお弁当の日はありません</p>', false)
            ->assertDontSee('g-days', false)
            ->assertDontSee('この日に頼めるお弁当はありません')
            ->assertDontSee('申込みの内容')
            ->assertDontSee('x-data="orderForm"', false);
    });

    it('どの日にも品目が無くても、受付中の日を直に開いたら、選択肢を出さずにその日の空の画面にする', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen'], ['name' => '休みの弁当', 'is_resting' => true]);

        guestMenuGet($seed['token'], '?date=2026-12-03')
            ->assertOk()
            ->assertSee('<p class="g-big">この日に頼めるお弁当はありません</p>', false)
            ->assertDontSee('g-days', false)
            ->assertDontSee('申込みの内容')
            ->assertDontSee('x-data="orderForm"', false);
    });
});

describe('申込みの内容と承諾の文', function (): void {
    it('品目×数・合計（税込・送料込み）・数量・支払・お届け・受付終了・取消・販売と調理の行と、承諾の文を出す', function (): void {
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
            ->and(guestMenuTexts($dom, '.g-kv > div'))->toBe([
                '数量1 品目 1〜99 食',
                '支払カードで前払い',
                'お届け12/3（木）の午前中・この現場',
                '受付終了12/2（水）11:45',
                '取消12/2（水）12:00 まで・全額を返金',
            ])
            ->and(guestMenuTexts($dom, '.g-summary .g-seller'))->toBe(['販売：昼タス／調理・お届け：おんたけ弁当'])
            ->and(guestMenuTexts($dom, '.g-consent'))->toBe(['ご注文の承諾のお知らせは、この後の画面でお渡しします（保存・印刷で控えられます）']);

        // 法で出す文は ⓘ に入れない（地の字で出す・D-41）
        expect(guestMenuTexts($dom, 'details'))->toBe([]);
    });

    it('選んだ日の受付終了と取消の期限を申込みの内容にも出す', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);

        $dom = guestMenuDom(guestMenuGet($seed['token'], '?date=2026-12-07')->assertOk());

        // 締切は暦の前日 12:00（営業しない日曜でも前日）

        expect(guestMenuTexts($dom, '.g-kv > div'))->toContain('お届け12/7（月）の午前中・この現場')
            ->toContain('受付終了12/6（日）11:45')
            ->toContain('取消12/6（日）12:00 まで・全額を返金');
    });

    it('数量・合計・直近の注文は app.js の名前だけで動かす（x-data に式を書かない）', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);

        $response = guestMenuGet($seed['token'])->assertOk();
        $dom = guestMenuDom($response);

        // x-for の <template> の中（recentOrder）は DOM の木の外なので、字で見る
        $response->assertSee('<template x-for="order in orders">', false)
            ->assertSee('<li x-data="recentOrder">', false);

        // 「決済へ」の form は x-action-form（actionForm・M3 の計画 PR-8）
        expect(guestMenuAttributes($dom, 'main [x-data]', 'x-data'))->toBe(['orderForm', 'orderItem', 'orderLine', 'actionForm', 'recentOrders'])
            // 直近の注文は JS が読めるまで隠す（JS が無ければ出す物が無い）
            ->and(guestMenuAttributes($dom, 'section[x-data="recentOrders"]', 'hidden'))->toBe([''])
            ->and(guestMenuAttributes($dom, 'section[x-data="recentOrders"]', 'data-order-url'))->toBe([url('/g/order')]);

        $js = (string) file_get_contents(public_path('js/app.js'));

        foreach (['orderForm', 'orderItem', 'orderLine', 'recentOrders', 'recentOrder'] as $name) {
            expect($js)->toContain("Alpine.data('{$name}'");
        }
    });
});
