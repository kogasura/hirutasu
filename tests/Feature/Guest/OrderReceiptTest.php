<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Seller\AddressMode;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| 注文者の完了画面（G-02・/g/order/{token}）の承諾の通知と領収書を HTTP で確かめる（設計書 §6-3 G-4 の (1)(2)(4)(5)・§9-10・
| D-28・D-29・D-42 の 5・6・M3 の計画 PR-10b・A-7）。ログインしない。
| 見る所: 試験の注文（livemode=false）には出さない・livemode=true で通知の全項目・取消済みは領収書を消す・領収書の中身
| （※・率ごとの対象額・注文の番号・登録の無い間は番号と税額を出さない）・注文の売り手の版から出す・印刷の CSS・灰色の字。
| 注文の行は DB に直に足す（作る経路は PR-8・factory はまだ無い。OrderStatusTest と同じ置き方）。
*/

/**
 * 店・現場・QR・お弁当の日（2026-12-03・木・締切は JST 2026-12-02 12:00）・注文 1 件を置き、完了画面のトークンを返す。
 * 明細は [品名, 売値, 数, 区分, 率]。注文の列は $order で上書きする。売り手の版は $seller（無ければトライアルの版を作る）。
 *
 * @param  array<string, mixed>  $order
 * @param  list<array{0: string, 1: int, 2: int, 3?: string, 4?: int}>  $lines
 * @return array{token: string, orderId: int}
 */
function receiptOrderSeed(array $order = [], ?Seller $seller = null, array $lines = [['唐揚げ弁当', 650, 2], ['焼き鮭弁当', 700, 1]]): array
{
    $kitchen = Kitchen::factory()->create([
        'name' => 'おんたけ弁当',
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create(['name' => '福島 庁舎改修現場']);
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    $seller ??= Seller::factory()->create(['valid_from' => now()->subDay()]);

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

    foreach ($lines as $line) {
        DB::table('order_lines')->insert([
            'order_id' => $orderId,
            'menu_item_id' => MenuItem::factory()->create(['kitchen_id' => $kitchen->id])->id,
            'name' => $line[0],
            'unit_price' => $line[1],
            'sale_price' => $line[1],
            'tax_category' => $line[3] ?? 'REDUCED',
            'tax_rate' => $line[4] ?? 8,
            'quantity' => $line[2],
            'created_at' => '2026-12-02 01:30:00.000000',
        ]);
    }

    return ['token' => $token, 'orderId' => $orderId];
}

/** 支払い済み（受取番号 12・JST 2026-12-02 10:31 に支払い） */
function receiptOrderPaid(array $extra = []): array
{
    return ['status' => 'PAID', 'receipt_no' => 12, 'paid_at' => '2026-12-02 01:31:00.000000', ...$extra];
}

/** 販売を始めた後の売り手の版（氏名・通知用の住所と電話あり）。表記の出し方は「請求で開示」にしておく */
function receiptLaunchedSeller(array $extra = []): Seller
{
    return Seller::factory()->create([
        'legal_name' => '山田 太郎',
        'trade_name' => '昼タス',
        'address_mode' => AddressMode::OnRequest,
        'notice_address' => '東京都千代田区丸の内 2-2-2',
        'notice_phone' => '050-1234-5678',
        'email' => 'hello@hirutasu.example',
        'valid_from' => now()->subDay(),
        ...$extra,
    ]);
}

function receiptOrderGet(string $token): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])->get('/g/order/'.$token);
}

/**
 * CSS の注釈を外した字。
 */
function receiptCss(string $file): string
{
    return (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(public_path('css/'.$file)));
}

describe('試験の注文（livemode=false）', function (): void {
    it('承諾の通知と領収書を出さず、「試験の注文です」を出す（計画 A-7・§9-10）', function (array $order): void {
        $seed = receiptOrderSeed(['livemode' => false, ...$order], receiptLaunchedSeller());

        receiptOrderGet($seed['token'])
            ->assertOk()
            ->assertSee('試験の注文です（お金は動いていません）')
            ->assertDontSee('ご注文の承諾のお知らせ')
            ->assertDontSee('領収書')
            ->assertDontSee('山田 太郎')
            ->assertDontSee('050-1234-5678');
        // print.css は取消の欄（PR-12）の形にも読むので、ここでは読むかを見ない
    })->with([
        '支払い済み' => [receiptOrderPaid()],
        '受けた後に取り消した' => [receiptOrderPaid(['status' => 'CANCELED', 'refund_status' => 'SUCCEEDED'])],
    ]);
});

describe('支払い済み（livemode=true）', function (): void {
    it('承諾の通知の全項目を、受取番号と中身の後に地の字で出す（特商法 13 条・G-4 の (1)）', function (): void {
        $seed = receiptOrderSeed(receiptOrderPaid(), receiptLaunchedSeller());

        receiptOrderGet($seed['token'])
            ->assertOk()
            ->assertDontSee('試験の注文です')
            ->assertSeeInOrder([
                '<span>No.</span><b>12</b>',
                '<b class="num">2,000</b>',
                '<section class="g-sec" aria-labelledby="g-notice">',
                '<h2 class="g-h2" id="g-notice">ご注文の承諾のお知らせ</h2>',
                '<p class="g-text">次のとおり、ご注文をお受けしました。</p>',
                '<dt>販売業者</dt><dd>山田 太郎（昼タス）</dd>',
                // 表記の出し方が「請求で開示」でも、承諾の通知には住所と電話を必ず出す（D-29）
                '<dt>住所</dt><dd>東京都千代田区丸の内 2-2-2</dd>',
                '<dt>電話</dt><dd class="num">050-1234-5678</dd>',
                '<dt>受けた代金</dt><dd class="num">2,000 円（税込・送料込み）</dd>',
                '<dt>受けた日時</dt><dd class="num">2026/12/2（水）10:31</dd>',
                '<dt>品目と数</dt><dd>唐揚げ弁当 2 食・焼き鮭弁当 1 食</dd>',
                '<dt>お届け</dt><dd>2026/12/3（木）の午前中・福島 庁舎改修現場</dd>',
                '<dt>受取番号</dt><dd class="num">No.12</dd>',
                '<dt>取消の方法</dt><dd>この画面の「注文を取り消す」で。2026/12/2（水）12:00 まで。代金の全額をカードに返金します</dd>',
                '</section>',
            ], false);
    });

    it('領収書を承諾の通知の後に出す: 品目 × 数 × 売値・軽減に ※・8% 対象・注文の番号・日付・店・発行者（G-4 の (2)・D-42 の 6）', function (): void {
        $seed = receiptOrderSeed(receiptOrderPaid(), receiptLaunchedSeller());

        receiptOrderGet($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                'ご注文の承諾のお知らせ',
                '<section class="g-sec" aria-labelledby="g-receipt">',
                '<h2 class="g-h2" id="g-receipt">領収書</h2>',
                '<th scope="col">品目</th><th scope="col" class="r">数</th><th scope="col" class="r">売値</th><th scope="col" class="r">金額</th>',
                '<tr><td>唐揚げ弁当 ※</td><td class="r">2</td><td class="r">650</td><td class="r">1,300</td></tr>',
                '<tr><td>焼き鮭弁当 ※</td><td class="r">1</td><td class="r">700</td><td class="r">700</td></tr>',
                '<tr><th scope="row" colspan="3">合計（税込）</th><td class="r">2,000 円</td></tr>',
                '<tr><th scope="row" colspan="3">8% 対象</th><td class="r">2,000 円</td></tr>',
                '<p class="g-note">※ は軽減税率（8%）の対象</p>',
                '<dt>注文の番号</dt><dd class="num">'.$seed['orderId'].'</dd>',
                '<dt>お支払い</dt><dd class="num">2026/12/2（水）</dd>',
                '<dt>お弁当の日</dt><dd class="num">2026/12/3（木）</dd>',
                '<dt>調理・お届け</dt><dd>おんたけ弁当</dd>',
                '<dt>発行</dt><dd>昼タス hello@hirutasu.example</dd>',
                '</section>',
            ], false)
            // 宛名は置かない（D-42 の 6）
            ->assertDontSee('宛名')
            ->assertDontSee('様</', false)
            // インボイスの登録が無い間は、登録番号と消費税額を出さない（D-28・Q-16）
            ->assertDontSee('登録番号')
            ->assertDontSee('消費税')
            ->assertDontSee('うち税')
            // 8% の税額（2,000 円の内税は 148 円）を出さない
            ->assertDontSee('148 円');
    });

    it('率の違う品目が混ざると、※ は軽減の品目にだけ付け、率ごとの対象額を小さい率から出す（和は合計）', function (): void {
        $seed = receiptOrderSeed(receiptOrderPaid(), receiptLaunchedSeller(), [
            ['唐揚げ弁当', 650, 2, 'REDUCED', 8],
            ['保冷バッグ', 300, 1, 'STANDARD', 10],
            ['焼き鮭弁当', 700, 1, 'REDUCED', 8],
        ]);

        receiptOrderGet($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<tr><td>唐揚げ弁当 ※</td>',
                '<tr><td>保冷バッグ</td><td class="r">1</td><td class="r">300</td><td class="r">300</td></tr>',
                '<tr><td>焼き鮭弁当 ※</td>',
                '<tr><th scope="row" colspan="3">合計（税込）</th><td class="r">2,300 円</td></tr>',
                '<tr><th scope="row" colspan="3">8% 対象</th><td class="r">2,000 円</td></tr>',
                '<tr><th scope="row" colspan="3">10% 対象</th><td class="r">300 円</td></tr>',
                '<p class="g-note">※ は軽減税率（8%）の対象</p>',
            ], false)
            ->assertDontSee('保冷バッグ ※');
    });

    it('軽減の率が 2 つ混ざると、※ の注記の率も「○% 対象」の行と同じく小さい率から並べる（明細の順によらない）', function (): void {
        $seed = receiptOrderSeed(receiptOrderPaid(), receiptLaunchedSeller(), [
            ['唐揚げ弁当', 650, 2, 'REDUCED', 8],
            ['焼き鮭弁当', 700, 1, 'REDUCED', 1],
        ]);

        receiptOrderGet($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<tr><th scope="row" colspan="3">1% 対象</th><td class="r">700 円</td></tr>',
                '<tr><th scope="row" colspan="3">8% 対象</th><td class="r">1,300 円</td></tr>',
                '<p class="g-note">※ は軽減税率（1%・8%）の対象</p>',
            ], false)
            ->assertDontSee('（8%・1%）');
    });

    it('軽減の品目が無い注文には ※ の注記を出さない', function (): void {
        $seed = receiptOrderSeed(receiptOrderPaid(), receiptLaunchedSeller(), [['保冷バッグ', 300, 2, 'STANDARD', 10]]);

        receiptOrderGet($seed['token'])
            ->assertOk()
            ->assertSee('<tr><th scope="row" colspan="3">10% 対象</th><td class="r">600 円</td></tr>', false)
            ->assertDontSee('% 対象</th><td class="r">0 円', false)
            ->assertDontSee('※');
    });

    it('売り手は注文の版から出す（後で版を足しても、通知と領収書は書き換わらない）', function (): void {
        $seed = receiptOrderSeed(receiptOrderPaid(), receiptLaunchedSeller());
        receiptLaunchedSeller([
            'legal_name' => '佐藤 花子',
            'trade_name' => '新しい屋号',
            'notice_address' => '大阪府大阪市北区 9-9-9',
            'notice_phone' => '050-9999-0000',
            'email' => 'new@hirutasu.example',
            'valid_from' => now()->subMinute(),
        ]);

        receiptOrderGet($seed['token'])
            ->assertOk()
            ->assertSee('<dt>販売業者</dt><dd>山田 太郎（昼タス）</dd>', false)
            ->assertSee('<dt>発行</dt><dd>昼タス hello@hirutasu.example</dd>', false)
            ->assertDontSee('佐藤 花子')
            ->assertDontSee('新しい屋号')
            ->assertDontSee('050-9999-0000')
            ->assertDontSee('new@hirutasu.example');
    });

    it('版に氏名・住所・電話が無い（トライアルの版）ときは、その行を出さず屋号を販売業者にする', function (): void {
        $seed = receiptOrderSeed(receiptOrderPaid());

        receiptOrderGet($seed['token'])
            ->assertOk()
            ->assertSee('<dt>販売業者</dt><dd>昼タス</dd>', false)
            ->assertDontSee('<dt>住所</dt>', false)
            ->assertDontSee('<dt>電話</dt>', false)
            ->assertSee('<dt>受取番号</dt><dd class="num">No.12</dd>', false)
            ->assertSee('<h2 class="g-h2" id="g-receipt">領収書</h2>', false);
    });
});

describe('取消済みと、受取番号の無い注文', function (): void {
    // 通知と領収書を出すかは返金の状態で分かれない。返金の状態ごとの字は OrderStatusTest で確かめる
    it('受けた後に取り消した注文は、領収書を消し、承諾の通知は書き換えずに残す（D-42 の 5・見本 c4）', function (): void {
        $seed = receiptOrderSeed(receiptOrderPaid(['status' => 'CANCELED', 'refund_status' => 'SUCCEEDED']), receiptLaunchedSeller());

        receiptOrderGet($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<span class="state state--fixed">取消済み</span>',
                '<dt>返金</dt><dd class="num">2,000 円（全額）</dd>',
                'ご注文の承諾のお知らせ',
                '<dt>販売業者</dt><dd>山田 太郎（昼タス）</dd>',
                '<dt>受けた代金</dt><dd class="num">2,000 円（税込・送料込み）</dd>',
                '<dt>受けた日時</dt><dd class="num">2026/12/2（水）10:31</dd>',
                '<dt>受取番号</dt><dd class="num">No.12</dd>',
            ], false)
            ->assertDontSee('g-receipt', false)
            ->assertDontSee('領収書')
            ->assertDontSee('合計（税込）')
            ->assertDontSee('8% 対象')
            ->assertDontSee('注文の番号');
    });

    // 時間切れと受け付けられなかった支払いには「メニューへ戻る」も置かない（ユーザーの決定 2026-11-30）
    it('確認中・時間切れ・受け付けられなかった支払いには、通知も領収書も出さない', function (array $order): void {
        $seed = receiptOrderSeed($order, receiptLaunchedSeller());

        receiptOrderGet($seed['token'])
            ->assertOk()
            ->assertDontSee('ご注文の承諾のお知らせ')
            ->assertDontSee('領収書')
            ->assertDontSee('山田 太郎')
            ->assertDontSee('css/print.css', false)
            ->assertDontSee('メニューへ戻る');
    })->with([
        '確認中' => [[]],
        '時間切れ' => [['status' => 'EXPIRED']],
        // 支払いは届いたが受けなかった（受取番号を振らない・自動の返金）
        '受け付けられなかった支払い' => [['status' => 'CANCELED', 'refund_status' => 'PENDING', 'paid_at' => '2026-12-02 03:01:00.000000']],
    ]);
});

describe('印刷（G-4 の (5)・見本 o7）', function (): void {
    it('承諾の通知を出す画面は print.css を読み、下のリンクに g-noprint を付ける', function (): void {
        $seed = receiptOrderSeed(receiptOrderPaid(), receiptLaunchedSeller());

        $html = (string) receiptOrderGet($seed['token'])->assertOk()->getContent();
        $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $links = array_map(
            fn (Element $link): string => (string) $link->getAttribute('href'),
            iterator_to_array($dom->querySelectorAll('link[rel="stylesheet"]')),
        );

        expect(array_values(array_filter($links, fn (string $href): bool => str_contains($href, '/css/print.css'))))->toHaveCount(1)
            ->and($dom->querySelector('footer.g-foot')?->getAttribute('class'))->toBe('g-foot g-noprint')
            // 承諾の通知と領収書は刷る（g-noprint を付けない）
            ->and($dom->querySelector('section[aria-labelledby="g-notice"]')?->getAttribute('class'))->toBe('g-sec')
            ->and($dom->querySelector('section[aria-labelledby="g-receipt"]')?->getAttribute('class'))->toBe('g-sec');
    });

    it('print.css は印刷で g-noprint を消し、欄を途中で割らない。通知と領収書の部品の形を持つ', function (): void {
        $css = receiptCss('print.css');

        preg_match_all('/@media\s+print\s*\{((?:[^{}]*\{[^{}]*\})*)\s*\}/', $css, $prints);
        $print = implode("\n", $prints[1]);

        expect($print)->toMatch('/\.g-noprint\s*\{[^}]*display\s*:\s*none\s*!important/')
            ->and($print)->toMatch('/\.g-sec\s*\{[^}]*break-inside\s*:\s*avoid/')
            // 画面の形は @media print の外に置く
            ->and($css)->toMatch('/(?:^|\})\s*\.g-sec\s*\{[^}]*display\s*:\s*flex/')
            ->and($css)->toMatch('/(?:^|\})\s*\.g-h2\s*\{[^}]*font-size/')
            ->and($css)->toMatch('/(?:^|\})\s*\.g-text\s*\{[^}]*font-size/')
            ->and($css)->toMatch('/(?:^|\})\s*\.g-note\s*\{[^}]*font-size/')
            ->and($css)->toMatch('/(?:^|\})\s*\.g-table tfoot th, \.g-table tfoot td\s*\{[^}]*font-weight\s*:\s*700/')
            // 印刷で消すのは操作と下のリンクだけで、g-sec そのものは消さない
            ->and($print)->not->toMatch('/\.g-sec\s*\{[^}]*display\s*:\s*none/');
    });

    it('通知と領収書の画面に灰色の字が無い（style 属性が無く、使う class の字の色は灰でない色だけ・画面の CSS と print.css）', function (): void {
        $seed = receiptOrderSeed(receiptOrderPaid(), receiptLaunchedSeller(), [
            ['唐揚げ弁当', 650, 2, 'REDUCED', 8],
            ['保冷バッグ', 300, 1, 'STANDARD', 10],
        ]);

        $html = (string) receiptOrderGet($seed['token'])->assertOk()->getContent();
        $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $classes = [];

        foreach ($dom->querySelectorAll('[class]') as $element) {
            foreach (preg_split('/\s+/', trim((string) $element->getAttribute('class'))) ?: [] as $class) {
                $classes[$class] = true;
            }
        }

        $colors = [];

        foreach ([...SCREEN_CSS_FILES, 'print.css'] as $file) {
            preg_match_all('/([^{}]+)\{([^{}]*)\}/', receiptCss($file), $rules, PREG_SET_ORDER);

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
        }

        $allowed = ['var(--text-1)', 'var(--text-2)', 'var(--text-3)', 'var(--key-900)', 'var(--key-1000)', 'var(--success)', 'var(--error)', 'var(--white)', 'var(--kakegami-ink)', 'inherit', 'currentcolor'];

        expect($html)->not->toMatch('/\sstyle\s*=/i')
            ->and($classes)->toHaveKeys(['g-sec', 'g-h2', 'g-text', 'g-note', 'g-table', 'g-kv', 'g-noprint'])
            ->and($colors)->toContain('.g-foot a => var(--key-900)');

        foreach ($colors as $color) {
            expect(in_array(explode(' => ', $color)[1], $allowed, true))->toBeTrue($color);
        }
    });
});
