<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Operator;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| 運営者が注文の領収書を開く（GET /ops/orders/{order}/receipt・設計書 §6-1 O-22・§13-2・M3 の計画 PR-13・A-16）。
| 見る所: 運営者だけが開ける（オーナーのログインでは /ops/login へ）・中身は完了画面の領収書と同じ部品・店名は今の kitchens.name
| （ユーザーの決定 2026-12-01）・開いたら監査に 1 行（OPERATOR・metadata なし）・試験の注文（livemode=false）も印つきで開き監査も 1 行
| （計画 A-7）・領収書の無い注文と無い注文は一律 404 で監査を書かない・監査が書けなければ出さない。
| 店・現場・QR は factory、注文の行は DB に直に足す（factory はまだ無い。tests/Feature/Guest/OrderReceiptTest と同じ置き方）。
*/

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
});

/**
 * 店・現場・お弁当の日（2026-12-03・木）・注文 1 件を置き、注文の id を返す。既定は livemode=true の PAID（受取番号 12・JST 2026-12-02 10:31 に支払い）。
 * 明細は唐揚げ弁当 650 円 × 2（軽減 8%）と保冷バッグ 300 円 × 1（標準 10%）。注文の列は $order で上書きする。
 *
 * @param  array<string, mixed>  $order
 * @return array{orderId: int, kitchen: Kitchen}
 */
function opsReceiptSeed(array $order = []): array
{
    $kitchen = Kitchen::factory()->create([
        'name' => 'おんたけ弁当',
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create(['name' => '福島 庁舎改修現場']);
    // 注文の (site_id, kitchen_id) は QR の行を指す（複合 FK）
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    $seller = Seller::factory()->create([
        'legal_name' => '山田 太郎',
        'trade_name' => '昼タス',
        'notice_address' => '東京都千代田区丸の内 2-2-2',
        'notice_phone' => '050-1234-5678',
        'email' => 'hello@hirutasu.example',
        'valid_from' => now()->subDay(),
    ]);

    $dayId = DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => '2026-12-03',
        'cutoff_at' => '2026-12-02 03:00:00.000000',
        'created_at' => '2026-12-02 01:00:00.000000',
        'updated_at' => '2026-12-02 01:00:00.000000',
    ]);

    $orderId = DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => 'PAID',
        'receipt_no' => 12,
        'paid_at' => '2026-12-02 01:31:00.000000',
        'hold_expires_at' => '2026-12-02 01:40:00.000000',
        'livemode' => true,
        'amount' => 1600,
        'site_name_snapshot' => $site->name,
        'site_prefecture_snapshot' => $site->prefecture,
        'site_address_snapshot' => $site->address,
        'seller_id' => $seller->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'notice_consent_version' => '2026-12-01',
        'created_at' => '2026-12-02 01:30:00.000000',
        'updated_at' => '2026-12-02 01:30:00.000000',
        ...$order,
    ]);

    foreach ([['唐揚げ弁当', 650, 2, 'REDUCED', 8], ['保冷バッグ', 300, 1, 'STANDARD', 10]] as [$name, $price, $quantity, $category, $rate]) {
        DB::table('order_lines')->insert([
            'order_id' => $orderId,
            'menu_item_id' => MenuItem::factory()->create(['kitchen_id' => $kitchen->id])->id,
            'name' => $name,
            'unit_price' => $price,
            'sale_price' => $price,
            'tax_category' => $category,
            'tax_rate' => $rate,
            'quantity' => $quantity,
            'created_at' => '2026-12-02 01:30:00.000000',
        ]);
    }

    return ['orderId' => $orderId, 'kitchen' => $kitchen];
}

describe('入れる人', function (): void {
    it('ログインしていないと /ops/login へ戻し、監査を書かない', function (): void {
        $seed = opsReceiptSeed();

        $this->get("/ops/orders/{$seed['orderId']}/receipt")->assertRedirect('/ops/login');

        expect(AuditLog::query()->count())->toBe(0);
    });

    it('オーナーのログインでは入れない（自分の店の注文でも /ops/login へ戻し、監査を書かない）', function (): void {
        $seed = opsReceiptSeed();
        $owner = KitchenAccount::factory()->create(['kitchen_id' => $seed['kitchen']->id]);

        $this->actingAs($owner, 'kitchen')
            ->get("/ops/orders/{$seed['orderId']}/receipt")
            ->assertRedirect('/ops/login');

        expect(AuditLog::query()->count())->toBe(0);
    });

    it('オーナーの組の道（/kitchen/orders/...）に領収書の口は無い', function (): void {
        $seed = opsReceiptSeed();
        $owner = KitchenAccount::factory()->create(['kitchen_id' => $seed['kitchen']->id]);

        $this->actingAs($owner, 'kitchen')
            ->get("/kitchen/orders/{$seed['orderId']}/receipt")
            ->assertNotFound();

        expect(AuditLog::query()->count())->toBe(0);
    });
});

describe('運営者が開く', function (): void {
    it('完了画面と同じ領収書の部品を出す（品目 × 数 × 売値・※・率ごとの対象額・注文の番号・日付・店・発行者）', function (): void {
        $seed = opsReceiptSeed();

        $this->actingAs($this->operator, 'operator')
            ->get("/ops/orders/{$seed['orderId']}/receipt")
            ->assertOk()
            ->assertSeeInOrder([
                '<h1>注文の領収書</h1>',
                '<section class="g-sec" aria-labelledby="g-receipt">',
                '<h2 class="g-h2" id="g-receipt">領収書</h2>',
                '<tr><td>唐揚げ弁当 ※</td><td class="r">2</td><td class="r">650</td><td class="r">1,300</td></tr>',
                '<tr><td>保冷バッグ</td><td class="r">1</td><td class="r">300</td><td class="r">300</td></tr>',
                '<tr><th scope="row" colspan="3">合計（税込）</th><td class="r">1,600 円</td></tr>',
                '<tr><th scope="row" colspan="3">8% 対象</th><td class="r">1,300 円</td></tr>',
                '<tr><th scope="row" colspan="3">10% 対象</th><td class="r">300 円</td></tr>',
                '<p class="g-note">※ は軽減税率（8%）の対象</p>',
                '<dt>注文の番号</dt><dd class="num">'.$seed['orderId'].'</dd>',
                '<dt>お支払い</dt><dd class="num">2026/12/2（水）</dd>',
                '<dt>お弁当の日</dt><dd class="num">2026/12/3（木）</dd>',
                '<dt>調理・お届け</dt><dd>おんたけ弁当</dd>',
                '<dt>発行</dt><dd>昼タス hello@hirutasu.example</dd>',
                '</section>',
            ], false)
            // 領収書だけを出す（承諾の通知と、売り手の氏名・住所・電話は出さない）。宛名・登録番号・消費税額も出さない（D-42 の 6・D-28）
            ->assertDontSee('ご注文の承諾のお知らせ')
            ->assertDontSee('山田 太郎')
            ->assertDontSee('050-1234-5678')
            ->assertDontSee('宛名')
            ->assertDontSee('登録番号')
            ->assertDontSee('消費税')
            // 本物の注文（livemode=true）には試験の印を出さない
            ->assertDontSee('試験の注文')
            ->assertDontSee('お金は動いていません');
    });

    it('店名は今の kitchens.name を出す（注文の後に店名を変えたら新しい名前・ユーザーの決定 2026-12-01）', function (): void {
        $seed = opsReceiptSeed();
        $seed['kitchen']->forceFill(['name' => 'おんたけ弁当 本店'])->save();

        $this->actingAs($this->operator, 'operator')
            ->get("/ops/orders/{$seed['orderId']}/receipt")
            ->assertOk()
            ->assertSee('<dt>調理・お届け</dt><dd>おんたけ弁当 本店</dd>', false);
    });

    it('どの店の注文も開ける（運営者は店の文脈の外で引く）', function (): void {
        $first = opsReceiptSeed();
        $second = opsReceiptSeed();

        foreach ([$first, $second] as $seed) {
            $this->actingAs($this->operator, 'operator')
                ->get("/ops/orders/{$seed['orderId']}/receipt")
                ->assertOk()
                ->assertSee('<dt>注文の番号</dt><dd class="num">'.$seed['orderId'].'</dd>', false);
        }
    });

    it('開くたびに監査に 1 行書く（OPERATOR・運営者の id・注文の id・metadata なし）', function (bool $livemode): void {
        $seed = opsReceiptSeed(['livemode' => $livemode]);

        $this->actingAs($this->operator, 'operator')->get("/ops/orders/{$seed['orderId']}/receipt")->assertOk();
        $this->actingAs($this->operator, 'operator')->get("/ops/orders/{$seed['orderId']}/receipt")->assertOk();

        $logs = AuditLog::query()->get();
        expect($logs)->toHaveCount(2)
            ->each(function ($log) use ($seed): void {
                $log->actor_type->toBe(ActorType::Operator)
                    ->actor_id->toBe($this->operator->id)
                    ->action->toBe('order.receipt_viewed')
                    ->target_type->toBe('order')
                    ->target_id->toBe((string) $seed['orderId'])
                    // metadata に PII と IP を書かない
                    ->metadata->toBeNull();
            });
    })->with([
        '本物の注文' => [true],
        // 試験の注文（livemode=false）も本物の注文と同じく書く（計画 A-7）
        '試験の注文' => [false],
    ]);

    it('監査が書けないときは領収書を出さない', function (): void {
        $seed = opsReceiptSeed();
        config(['app.debug' => false]);
        AuditLog::creating(static function (): never {
            throw new RuntimeException('監査を書けません。');
        });

        $this->actingAs($this->operator, 'operator')
            ->get("/ops/orders/{$seed['orderId']}/receipt")
            ->assertStatus(500)
            ->assertDontSee('唐揚げ弁当')
            ->assertDontSee('hello@hirutasu.example');

        expect(AuditLog::query()->count())->toBe(0);
    });

    it('print.css を 1 つ読み、style 属性を使わない（印刷は完了画面と同じ A5 の縦）', function (): void {
        $seed = opsReceiptSeed();

        $html = (string) $this->actingAs($this->operator, 'operator')
            ->get("/ops/orders/{$seed['orderId']}/receipt")
            ->assertOk()
            ->getContent();
        $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $links = array_map(
            fn (Element $link): string => (string) $link->getAttribute('href'),
            iterator_to_array($dom->querySelectorAll('link[rel="stylesheet"]')),
        );

        expect(array_values(array_filter($links, fn (string $href): bool => str_contains($href, '/css/print.css'))))->toHaveCount(1)
            ->and($html)->not->toMatch('/\sstyle\s*=/i');
    });
});

describe('試験の注文（livemode=false・計画 A-7）', function (): void {
    it('支払い済みの試験の注文も開き、領収書の上に「試験の注文です（お金は動いていません）」の印を出す', function (): void {
        $seed = opsReceiptSeed(['livemode' => false]);

        $this->actingAs($this->operator, 'operator')
            ->get("/ops/orders/{$seed['orderId']}/receipt")
            ->assertOk()
            ->assertSeeInOrder([
                '<h1>注文の領収書</h1>',
                '<section class="g-sec" aria-labelledby="g-receipt">',
                '<div class="notice notice--alert" role="note">',
                '<strong class="grow">試験の注文です（お金は動いていません）</strong>',
                '<h2 class="g-h2" id="g-receipt">領収書</h2>',
                '<tr><td>唐揚げ弁当 ※</td><td class="r">2</td><td class="r">650</td><td class="r">1,300</td></tr>',
            ], false)
            // 印は印刷でも刷る（設計書 §13-2）。印刷で隠す g-noprint を付けない
            ->assertDontSee('notice notice--alert g-noprint', false)
            // 承諾の通知は運営者の領収書に置かない（本物の注文と同じ）
            ->assertDontSee('ご注文の承諾のお知らせ')
            ->assertDontSee('山田 太郎');
    });

    it('印は領収書の欄（.g-sec）の中に 1 つだけ置く（印刷で欄が次の紙へ送られても、印が領収書と離れない）', function (): void {
        $seed = opsReceiptSeed(['livemode' => false]);

        $html = (string) $this->actingAs($this->operator, 'operator')
            ->get("/ops/orders/{$seed['orderId']}/receipt")
            ->assertOk()
            ->getContent();
        $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $marks = iterator_to_array($dom->querySelectorAll('.notice'));
        $inSection = iterator_to_array($dom->querySelectorAll('section.g-sec[aria-labelledby="g-receipt"] > .notice'));

        expect($marks)->toHaveCount(1)
            ->and($inSection)->toHaveCount(1)
            ->and(trim((string) $inSection[0]->textContent))->toBe('試験の注文です（お金は動いていません）');
    });
});

describe('開けない注文（一律 404・監査を書かない）', function (): void {
    it('領収書の無い注文は 404', function (array $order): void {
        $seed = opsReceiptSeed($order);

        $this->actingAs($this->operator, 'operator')
            ->get("/ops/orders/{$seed['orderId']}/receipt")
            ->assertNotFound()
            ->assertDontSee('唐揚げ弁当');

        expect(AuditLog::query()->count())->toBe(0);
    })->with([
        '確認中' => [['status' => 'PENDING', 'receipt_no' => null, 'paid_at' => null]],
        '時間切れ' => [['status' => 'EXPIRED', 'receipt_no' => null, 'paid_at' => null]],
        // 取り消した注文では領収書を消す（D-42 の 5）
        '受けた後に取り消した' => [['status' => 'CANCELED', 'refund_status' => 'SUCCEEDED']],
        '受け付けられなかった支払い' => [['status' => 'CANCELED', 'receipt_no' => null, 'refund_status' => 'PENDING']],
        // 試験の注文でも、PAID でなければ領収書は無い
        '試験の注文の確認中' => [['livemode' => false, 'status' => 'PENDING', 'receipt_no' => null, 'paid_at' => null]],
        '試験の注文を受けた後に取り消した' => [['livemode' => false, 'status' => 'CANCELED', 'refund_status' => 'SUCCEEDED']],
    ]);

    it('無い注文の id は 404', function (): void {
        $seed = opsReceiptSeed();

        $this->actingAs($this->operator, 'operator')
            ->get('/ops/orders/'.($seed['orderId'] + 1).'/receipt')
            ->assertNotFound();

        expect(AuditLog::query()->count())->toBe(0);
    });

    it('数字でない注文の id は 404（MySQL が「1abc」を 1 と読み替えて別の注文に当たらないよう route で弾く）', function (): void {
        $seed = opsReceiptSeed();

        $this->actingAs($this->operator, 'operator')
            ->get("/ops/orders/{$seed['orderId']}abc/receipt")
            ->assertNotFound();

        expect(AuditLog::query()->count())->toBe(0);
    });

    it('int に収まらない桁の多い注文の id は 404（500 にしない）', function (): void {
        opsReceiptSeed();

        $this->actingAs($this->operator, 'operator')
            ->get('/ops/orders/99999999999999999999/receipt')
            ->assertNotFound();

        expect(AuditLog::query()->count())->toBe(0);
    });
});
