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
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| 注文者のメニュー（G-01 の中身・設計書 §13-2・§6-5・M3 の計画 PR-7b）を HTTP で確かめる。ログインしない。
| 受付中のお弁当の日（近い順に 5 件・受付終了を過ぎた日・休業日・作り済みの日）・選ぶ日・品目（別の店・休み・日替わり・消した品目）・
| 売値（店の価格＋加算額）・写真・申込みの内容・承諾の文・灰色の字が無いことを見る。
| 時刻は 2026-12-02（水）10:28（JST）に止める（見本の場面）。営業する曜日は既定の月〜金。
*/

/** 見本の場面の今（JST の 2026-12-02 10:28） */
const GUEST_MENU_NOW = '2026-12-02 01:28:00';

/**
 * 掲載中の店・現場・QR・今効く売り手の版を置き、QR のトークンを返す。
 *
 * @return array{token: string, site: Site, kitchen: Kitchen}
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
    Seller::factory()->create(['trade_name' => '昼タス', 'valid_from' => now()->subDay()]);

    return ['token' => $token, 'site' => $site, 'kitchen' => $kitchen];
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
 * 作り済みのお弁当の日を DB に直に足す（factory はまだ無い）。
 */
function guestMenuServiceDay(Kitchen $kitchen, string $date, string $cutoffUtc, string $status = 'OPEN'): void
{
    DB::table('service_days')->insert([
        'kitchen_id' => $kitchen->id,
        'service_date' => $date,
        'status' => $status,
        'cutoff_at' => $cutoffUtc.'.000000',
        'created_at' => '2026-12-01 00:00:00.000000',
        'updated_at' => '2026-12-01 00:00:00.000000',
    ]);
}

function guestMenuGet(string $token, string $query = ''): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->get('/g/'.$token.$query);
}

/**
 * 画面の要素を CSS のセレクタで引き、字（前後の空白を除く）を並べる。
 *
 * @return list<string>
 */
function guestMenuTexts(TestResponse $response, string $selector): array
{
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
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
function guestMenuAttributes(TestResponse $response, string $selector, string $attribute): array
{
    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    $values = [];

    foreach ($dom->querySelectorAll($selector) as $element) {
        $values[] = $element->getAttribute($attribute);
    }

    return $values;
}

/**
 * app.css の規則のうち、ページで使う class を含む物の color の値。注釈は外して見る。
 *
 * @return list<string> 「セレクタ => 値」
 */
function guestMenuTextColors(string $html): array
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

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(GUEST_MENU_NOW, 'UTC'));
});

describe('お弁当の日', function (): void {
    it('受付中の日を近い順に 5 件、リンク（同じパスの ?date=）で出し、近い日を選ぶ', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当']);

        $response = guestMenuGet($seed['token'])->assertOk();

        expect(guestMenuTexts($response, '.g-days a'))->toBe(['12/3（木）', '12/4（金）', '12/7（月）', '12/8（火）', '12/9（水）'])
            ->and(guestMenuAttributes($response, '.g-days a', 'href'))->toBe([
                '?date=2026-12-03', '?date=2026-12-04', '?date=2026-12-07', '?date=2026-12-08', '?date=2026-12-09',
            ])
            ->and(guestMenuAttributes($response, '.g-days a', 'aria-current'))->toBe(['date', null, null, null, null])
            ->and(guestMenuTexts($response, '.kakegami'))->toBe(['12/3（木）明日'])
            ->and(guestMenuTexts($response, '.g-terms > div'))->toBe(['受付終了12/2（水）11:45', '取消の期限12/2（水）12:00']);

        // トークンを画面に出さない
        $response->assertDontSee($seed['token'], false);
    });

    it('?date= で受付中の日を選ぶ。受付中でない日・形の違う字は近い日にする', function (string $query, string $current, string $kakegami): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);

        $response = guestMenuGet($seed['token'], $query)->assertOk();

        expect(guestMenuTexts($response, '.g-days a[aria-current="date"]'))->toBe([$current])
            ->and(guestMenuTexts($response, '.kakegami'))->toBe([$kakegami]);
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

        $response = guestMenuGet($seed['token'], '?date=2026-12-03')->assertOk();

        expect(guestMenuTexts($response, '.g-days a')[0])->toBe($first)
            ->and(guestMenuTexts($response, '.g-days a[aria-current="date"]'))->toBe([$first]);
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

        $response = guestMenuGet($seed['token'], '?date=2026-12-08')->assertOk();

        expect(guestMenuTexts($response, '.g-days a'))->toBe(['12/3（木）', '12/8（火）', '12/9（水）', '12/10（木）', '12/11（金）'])
            ->and(guestMenuTexts($response, '.g-terms > div'))->toBe(['受付終了12/7（月）10:45', '取消の期限12/7（月）11:00']);
    });

    it('別の店の休業日と作り済みの日は効かない', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);
        $other = Kitchen::factory()->create();
        KitchenClosure::factory()->create(['kitchen_id' => $other->id, 'date' => '2026-12-03']);
        guestMenuServiceDay($other, '2026-12-04', '2026-12-03 03:00:00', 'CLOSED');

        $response = guestMenuGet($seed['token'])->assertOk();

        expect(guestMenuTexts($response, '.g-days a'))->toBe(['12/3（木）', '12/4（金）', '12/7（月）', '12/8（火）', '12/9（水）']);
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

        expect(guestMenuTexts($response, '.g-item-name'))->toBe(['唐揚げ弁当', '焼き鮭弁当'])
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

        expect(guestMenuTexts($response, '.g-item-name'))->toBe(['朴葉みそ弁当'])
            ->and(guestMenuTexts($response, '.g-price'))->toBe(['700 円'])
            ->and((string) $response->getContent())->not->toContain('日替わり A')
            ->not->toContain('日替わり B')
            ->not->toContain('生姜焼き弁当')
            ->not->toContain('別の店の日替わり');

        $next = guestMenuGet($seed['token'], '?date=2026-12-04')->assertOk();

        expect(guestMenuTexts($next, '.g-item-name'))->toBe(['生姜焼き弁当', 'あさっての B']);
    });

    it('売値は店の価格＋現場の加算額', function (int $markup, string $price): void {
        $seed = guestMenuSeed($markup);
        guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'unit_price' => 650]);

        $response = guestMenuGet($seed['token'])->assertOk();

        expect(guestMenuTexts($response, '.g-price'))->toBe([$price.' 円'])
            ->and(guestMenuAttributes($response, '.g-items > li', 'data-price'))->toBe([str_replace(',', '', $price)]);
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

        expect(guestMenuAttributes($response, '.g-items img.photo', 'src'))->toBe([route('public.photo', ['token' => $image->public_key])])
            ->and(guestMenuAttributes($response, '.g-items img.photo', 'alt'))->toBe([''])
            ->and($response->getContent())->not->toContain($stopped->public_key)
            ->and(guestMenuAttributes($response, '.g-items span.photo', 'aria-hidden'))->toBe(['true', 'true']);
    });

    it('品目の行に数量の −／＋ と 0〜99 の数の欄を出す（JS が無くても数を打てる）', function (): void {
        $seed = guestMenuSeed();
        $item = guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当']);

        $response = guestMenuGet($seed['token'])->assertOk();

        expect(guestMenuAttributes($response, '.g-qty-in', 'name'))->toBe(['qty['.$item->id.']'])
            ->and(guestMenuAttributes($response, '.g-qty-in', 'min'))->toBe(['0'])
            ->and(guestMenuAttributes($response, '.g-qty-in', 'max'))->toBe(['99'])
            ->and(guestMenuAttributes($response, '.g-qty-in', 'value'))->toBe(['0'])
            ->and(guestMenuAttributes($response, '.g-qty-btn', 'aria-label'))->toBe(['1 つ減らす', '1 つ増やす'])
            ->and(guestMenuAttributes($response, '.g-qty-btn', 'type'))->toBe(['button', 'button'])
            // 0 のときは − を押せない形
            ->and(guestMenuAttributes($response, '.g-qty-btn', 'aria-disabled'))->toBe(['true', null])
            ->and(guestMenuAttributes($response, '.g-qty', 'aria-labelledby'))->toBe(['g-item-'.$item->id]);
    });

    it('受付中の日に出す品目が無ければ、日は出し、品目と申込みの内容は出さない', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen'], ['name' => '休みの弁当', 'is_resting' => true]);

        guestMenuGet($seed['token'])
            ->assertOk()
            ->assertSee('g-days', false)
            ->assertSee('<p class="g-big">この日に頼めるお弁当はありません</p>', false)
            ->assertDontSee('申込みの内容')
            ->assertDontSee('x-data="orderForm"', false);
    });
});

describe('申込みの内容と承諾の文', function (): void {
    it('品目×数・合計（税込・送料込み）・数量・支払・お届け・受付終了・取消・販売と調理の行と、承諾の文を出す', function (): void {
        $seed = guestMenuSeed();
        $karaage = guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'unit_price' => 650, 'sort_order' => 1]);
        $sake = guestMenuItem($seed['kitchen'], ['name' => '焼き鮭弁当', 'unit_price' => 700, 'sort_order' => 2]);

        $response = guestMenuGet($seed['token'])->assertOk();

        expect(guestMenuTexts($response, '.g-summary .section-label'))->toBe(['申込みの内容'])
            ->and(guestMenuTexts($response, '.g-lines li'))->toBe(['まだ選んでいません', '唐揚げ弁当 × 00 円', '焼き鮭弁当 × 00 円'])
            // 選んでいない品目の行は隠しておき、端末の中で数を入れたら出す（orderLine）
            ->and(guestMenuAttributes($response, '.g-lines li[x-data="orderLine"]', 'hidden'))->toBe(['', ''])
            ->and(guestMenuAttributes($response, '.g-lines li[x-data="orderLine"]', 'data-item-id'))->toBe([(string) $karaage->id, (string) $sake->id])
            ->and(guestMenuTexts($response, '.g-total'))->toBe(['合計0円（税込・送料込み）'])
            ->and(guestMenuTexts($response, '.g-kv > div'))->toBe([
                '数量1 品目 1〜99 食',
                '支払カードで前払い',
                'お届け12/3（木）の午前中・この現場',
                '受付終了12/2（水）11:45',
                '取消12/2（水）12:00 まで・全額を返金',
            ])
            ->and(guestMenuTexts($response, '.g-summary .g-seller'))->toBe(['販売：昼タス／調理・お届け：おんたけ弁当'])
            ->and(guestMenuTexts($response, '.g-consent'))->toBe(['ご注文の承諾のお知らせは、この後の画面でお渡しします（保存・印刷で控えられます）']);

        // 法で出す文は ⓘ に入れない（地の字で出す・D-41）
        expect(guestMenuTexts($response, 'details'))->toBe([]);
    });

    it('選んだ日の受付終了と取消の期限を申込みの内容にも出す', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);

        $response = guestMenuGet($seed['token'], '?date=2026-12-07')->assertOk();

        // 締切は暦の前日 12:00（営業しない日曜でも前日）

        expect(guestMenuTexts($response, '.g-kv > div'))->toContain('お届け12/7（月）の午前中・この現場')
            ->toContain('受付終了12/6（日）11:45')
            ->toContain('取消12/6（日）12:00 まで・全額を返金');
    });

    it('数量・合計・直近の注文は app.js の名前だけで動かす（x-data に式を書かない）', function (): void {
        $seed = guestMenuSeed();
        guestMenuItem($seed['kitchen']);

        $response = guestMenuGet($seed['token'])->assertOk();

        // x-for の <template> の中（recentOrder）は DOM の木の外なので、字で見る
        $response->assertSee('<template x-for="order in orders">', false)
            ->assertSee('<li x-data="recentOrder">', false);

        expect(guestMenuAttributes($response, '[x-data]', 'x-data'))->toBe(['orderForm', 'orderItem', 'orderLine', 'recentOrders'])
            // 直近の注文は JS が読めるまで隠す（JS が無ければ出す物が無い）
            ->and(guestMenuAttributes($response, 'section[x-data="recentOrders"]', 'hidden'))->toBe([''])
            ->and(guestMenuAttributes($response, 'section[x-data="recentOrders"]', 'data-order-url'))->toBe([url('/g/order')]);

        $js = (string) file_get_contents(public_path('js/app.js'));

        foreach (['orderForm', 'orderItem', 'orderLine', 'recentOrders', 'recentOrder'] as $name) {
            expect($js)->toContain("Alpine.data('{$name}'");
        }
    });
});

describe('画面の決まり', function (): void {
    it('灰色の字が無い（style 属性が無く、使う class の字の色は灰でない色だけ）', function (bool $launched): void {
        config(['hirutasu.launched' => $launched]);
        $seed = guestMenuSeed();
        $item = guestMenuItem($seed['kitchen'], ['name' => '唐揚げ弁当']);
        MenuItemImage::factory()->forItem($item)->create();

        $html = (string) guestMenuGet($seed['token'])->assertOk()->getContent();

        $allowed = ['var(--text-1)', 'var(--text-2)', 'var(--text-3)', 'var(--key-900)', 'var(--key-1000)', 'var(--success)', 'var(--error)', 'var(--white)', 'var(--kakegami-ink)', 'inherit', 'currentcolor'];

        $colors = guestMenuTextColors($html);

        expect($html)->not->toMatch('/\sstyle\s*=/i')
            // 何も見ずに通らないように（日のリンク・数量のボタン・掛け紙の帯の字の色は必ず当たる）
            ->and($colors)->toContain('.g-day => var(--text-1)')
            ->toContain('.g-qty-btn => var(--key-900)')
            ->toContain('.kakegami => var(--kakegami-ink)');

        foreach ($colors as $color) {
            expect(in_array(explode(' => ', $color)[1], $allowed, true))->toBeTrue($color);
        }
    })->with(['トライアル' => false, '販売を始めた後' => true]);
});
