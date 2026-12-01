<?php

declare(strict_types=1);

// 助けの関数を、このファイルだけの名前空間に置く（Pest は全部の試験のファイルを 1 つのプロセスで読む）。

namespace Tests\Feature\Guest\OrderCancelTest;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Jobs\RequestRefund;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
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
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeGateway;

uses(RefreshDatabase::class);

/*
| 注文者の取消（G-03・POST /g/order/{token}/cancel・設計書 §6-3 G-6・§12-1・§13-2・M3 の計画 PR-12・A-5・A-14・A-16）を HTTP で確かめる。
| 取り消せるのは PAID・お弁当の日が OPEN・締切（行の cutoff_at）より前だけ。締切ちょうどは断る。
| 返金の依頼は tx の後に RequestRefund のジョブで積む（Queue::fake で積んだことと中身を assert する）。
| 二度押しでもジョブは 1 回。依頼が通らなくても（Stripe の失敗・ジョブを積めない）取消は確定する。
| ロックの順（tx の最初がお弁当の日の行の FOR UPDATE、次が注文の行の FOR UPDATE）・PRG・一律 404・完了画面の出し分け（c1〜c5）を見る。
| Stripe は FakeStripeGateway にする。注文の行は DB に直に足す（OrderStatusTest と同じ置き方）。
| 時刻: お弁当の日は 2026-12-03（木）・締切は JST 2026-12-02 12:00（UTC 03:00）。既定の今は JST 2026-12-02 11:00。
*/

/** 締切（UTC） */
const CUTOFF = '2026-12-02 03:00:00';

/**
 * 店・現場・QR・売り手の版・お弁当の日・注文 1 件（既定は PAID・受取番号 12・合計 2,000 円）を置き、完了画面のトークンを返す。
 *
 * @param  array<string, mixed>  $order
 * @return array{token: string, orderId: int, dayId: int}
 */
function seed(array $order = [], string $dayStatus = 'OPEN', ?Seller $seller = null): array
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
        'status' => $dayStatus,
        'cutoff_at' => CUTOFF.'.000000',
        'created_at' => '2026-12-01 01:00:00.000000',
        'updated_at' => '2026-12-01 01:00:00.000000',
    ]);

    $token = Tokens::generate();

    $orderId = DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => 'PAID',
        'receipt_no' => 12,
        'paid_at' => '2026-12-02 01:31:00.000000',
        'hold_expires_at' => '2026-12-02 01:40:00.000000',
        'checkout_session_id' => 'cs_test_'.$token,
        'payment_intent_id' => 'pi_test_'.$token,
        'livemode' => true,
        'amount' => 2000,
        'site_name_snapshot' => $site->name,
        'site_prefecture_snapshot' => $site->prefecture,
        'site_address_snapshot' => $site->address,
        'seller_id' => $seller->id,
        'stripe_account_id' => 'acct_fake_for_tests',
        'access_token_hash' => app(Tokens::class)->hash($token),
        'notice_consent_version' => '2026-12-01',
        'created_at' => '2026-12-02 01:30:00.000000',
        'updated_at' => '2026-12-02 01:30:00.000000',
        ...$order,
    ]);

    foreach ([['唐揚げ弁当', 650, 2], ['焼き鮭弁当', 700, 1]] as [$name, $price, $quantity]) {
        DB::table('order_lines')->insert([
            'order_id' => $orderId,
            'menu_item_id' => MenuItem::factory()->create(['kitchen_id' => $kitchen->id])->id,
            'name' => $name,
            'unit_price' => $price,
            'sale_price' => $price,
            'tax_category' => 'REDUCED',
            'tax_rate' => 8,
            'quantity' => $quantity,
            'created_at' => '2026-12-02 01:30:00.000000',
        ]);
    }

    return ['token' => $token, 'orderId' => $orderId, 'dayId' => $dayId];
}

function post(string $token): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.30'])->post('/g/order/'.$token.'/cancel');
}

function show(string $token): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.30'])->get('/g/order/'.$token);
}

/**
 * @return array{status: string, refund_status: string|null, refund_id: string|null, receipt_no: int|null}
 */
function state(int $orderId): array
{
    $row = DB::table('orders')->where('id', $orderId)->first(['status', 'refund_status', 'refund_id', 'receipt_no']);
    assert($row !== null);

    return ['status' => $row->status, 'refund_status' => $row->refund_status, 'refund_id' => $row->refund_id, 'receipt_no' => $row->receipt_no];
}

/**
 * 注文の監査の行（古い順）。
 *
 * @return list<AuditLog>
 */
function audits(int $orderId): array
{
    /** @var list<AuditLog> */
    return AuditLog::query()->where('target_type', 'order')->where('target_id', (string) $orderId)->orderBy('id')->get()->all();
}

/** 取消の form（action が取消の URL の form）の数 */
function cancelForms(string $html, string $token): int
{
    return substr_count($html, 'action="'.route('public.guest.order.cancel', ['token' => $token]).'"');
}

/**
 * app.css と print.css の規則のうち、ページで使う class を含む物の color の値（OrderStatusTest と同じ見方）。
 *
 * @return list<string> 「セレクタ => 値」
 */
function textColors(string $html): array
{
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $classes = [];

    foreach ($dom->querySelectorAll('[class]') as $element) {
        foreach (preg_split('/\s+/', trim((string) $element->getAttribute('class'))) ?: [] as $class) {
            $classes[$class] = true;
        }
    }

    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(public_path('css/app.css')).(string) file_get_contents(public_path('css/print.css')));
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
    $this->travelTo(CarbonImmutable::parse('2026-12-02 02:00:00', 'UTC'));
    $this->stripe = FakeStripeGateway::install();
});

describe('取り消す', function (): void {
    it('PAID を CANCELED・返金の手続き中にし、tx の後に返金のジョブを 1 つ積み、監査を 1 行書いて完了画面へ 303 で戻す', function (): void {
        Queue::fake();
        $seed = seed();

        post($seed['token'])
            ->assertStatus(303)
            ->assertRedirect(route('public.guest.order', ['token' => $seed['token']]))
            ->assertSessionHas('notice', ['for' => 'order-cancel', 'text' => '取り消しました', 'tone' => 'ok']);

        expect(state($seed['orderId']))->toBe(['status' => 'CANCELED', 'refund_status' => 'PENDING', 'refund_id' => null, 'receipt_no' => 12]);

        Queue::assertPushed(RequestRefund::class, 1);
        Queue::assertPushed(RequestRefund::class, fn (RequestRefund $job): bool => $job->orderId === $seed['orderId'] && $job->actor === ActorType::Guest);
        // 要求の中で Stripe を待たない（A-14）
        $this->stripe->assertNothingCalled();

        $audits = audits($seed['orderId']);
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->actor_type)->toBe(ActorType::Guest)
            ->and($audits[0]->actor_id)->toBeNull()
            ->and($audits[0]->action)->toBe('order.canceled')
            // PII（呼び名・現場の住所）・IP・決済の ID を書かない
            ->and($audits[0]->metadata)->toBe(['detail' => ['from' => 'PAID', 'reason' => 'guest']]);
    });

    it('PRG: 戻った完了画面は「取り消しました」・取消済み・取消と返金の欄を出し、受取番号の見せ場・領収書・取消のボタンを出さない（c4）', function (): void {
        Queue::fake();
        $seed = seed(seller: Seller::factory()->create(['legal_name' => '山田 太郎', 'valid_from' => now()->subDay()]));

        post($seed['token'])->assertStatus(303);

        $html = (string) show($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<span class="grow">取り消しました</span>',
                '<span class="state state--fixed">取消済み</span>',
                '<h2 class="g-h2" id="g-refund">取消と返金</h2>',
                '<dt>返金</dt><dd class="num">2,000 円（全額）</dd>',
                '<span class="state state--fixed">返金の手続き中</span>',
                // 承諾の通知は取り消しても残す（書き換えない・G-4）
                'ご注文の承諾のお知らせ',
                'No.12',
            ], false)
            ->assertDontSee('class="g-pickup"', false)
            ->assertDontSee('<h2 class="g-h2" id="g-receipt">', false)
            ->assertDontSee('領収書')
            ->getContent();

        expect(cancelForms($html, $seed['token']))->toBe(0);

        // 知らせは 1 回だけ（flash）
        show($seed['token'])->assertOk()->assertDontSee('取り消しました');
    });

    it('締切の 1 秒前なら取り消せる', function (): void {
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse(CUTOFF, 'UTC')->subSecond());
        $seed = seed();

        post($seed['token'])->assertStatus(303);

        expect(state($seed['orderId'])['status'])->toBe('CANCELED');
        Queue::assertPushed(RequestRefund::class, 1);
    });

    it('試験の注文（livemode=false）も取り消して返金を頼む（お金は動かないが、Stripe の試験の返金で状態をそろえる）', function (): void {
        Queue::fake();
        $seed = seed(['livemode' => false]);

        post($seed['token'])->assertStatus(303);

        expect(state($seed['orderId'])['status'])->toBe('CANCELED');
        Queue::assertPushed(RequestRefund::class, 1);
    });
});

describe('断る', function (): void {
    it('締切ちょうど・締切の後は取り消さず、ジョブも監査も無く、期限を過ぎた知らせで完了画面へ戻す（c3）', function (string $now): void {
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
        $seed = seed();

        post($seed['token'])
            ->assertStatus(303)
            ->assertRedirect(route('public.guest.order', ['token' => $seed['token']]))
            ->assertSessionHas('notice', ['for' => 'order-cancel', 'text' => '取消の期限を過ぎたので、取り消せませんでした', 'tone' => 'alert']);

        expect(state($seed['orderId']))->toBe(['status' => 'PAID', 'refund_status' => null, 'refund_id' => null, 'receipt_no' => 12])
            ->and(audits($seed['orderId']))->toBe([]);
        Queue::assertNothingPushed();

        $html = (string) show($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<div class="notice notice--alert" role="status" tabindex="-1" x-data="flashNotice">',
                '取消の期限を過ぎたので、取り消せませんでした',
                '<span class="state state--done">支払い済み</span>',
                '<h2 class="section-label" id="g-cancel">取消</h2>',
                '取消の期限（<b class="num">12/2（水）12:00</b>）を過ぎました',
            ], false)
            ->getContent();

        expect(cancelForms($html, $seed['token']))->toBe(0);
    })->with(['締切ちょうど' => CUTOFF, '締切の後' => '2026-12-02 05:00:00']);

    it('お弁当の日が OPEN でない（締めた）なら、締切の前でも取り消さない', function (string $dayStatus): void {
        Queue::fake();
        $seed = seed(dayStatus: $dayStatus);

        post($seed['token'])->assertStatus(303)->assertSessionHas('notice.tone', 'alert');

        expect(state($seed['orderId'])['status'])->toBe('PAID');
        Queue::assertNothingPushed();
        expect(cancelForms((string) show($seed['token'])->getContent(), $seed['token']))->toBe(0);
    })->with(['CLOSED', 'DISPATCHED']);

    it('PAID でない注文（確認中・時間切れ・受け付けられなかった支払い）は何も変えず、知らせを出さずに戻す', function (array $order): void {
        Queue::fake();
        $seed = seed($order);
        $before = state($seed['orderId']);

        post($seed['token'])
            ->assertStatus(303)
            ->assertRedirect(route('public.guest.order', ['token' => $seed['token']]))
            ->assertSessionMissing('notice');

        expect(state($seed['orderId']))->toBe($before)
            ->and(audits($seed['orderId']))->toBe([]);
        Queue::assertNothingPushed();
        expect(cancelForms((string) show($seed['token'])->getContent(), $seed['token']))->toBe(0);
    })->with([
        '確認中' => [['status' => 'PENDING', 'receipt_no' => null, 'paid_at' => null, 'payment_intent_id' => null]],
        '時間切れ' => [['status' => 'EXPIRED', 'receipt_no' => null, 'paid_at' => null, 'payment_intent_id' => null]],
        '受け付けられなかった支払い' => [['status' => 'CANCELED', 'receipt_no' => null, 'paid_at' => null, 'refund_status' => 'PENDING']],
    ]);

    it('知らないトークン・形の違うトークンは、どの route にも当たらない道と同じ本文の 404 で、何も変えない', function (\Closure $break): void {
        Queue::fake();
        $seed = seed();
        $expected = (string) test()->get('/__order-cancel/no-such-page')->assertNotFound()->getContent();

        $response = post($break($seed))->assertNotFound();

        expect((string) $response->getContent())->toBe($expected)
            ->and(state($seed['orderId'])['status'])->toBe('PAID');
        Queue::assertNothingPushed();
    })->with([
        '知らないトークン' => [fn (array $seed): string => Tokens::generate()],
        '形の違うトークン（31 字）' => [fn (array $seed): string => substr($seed['token'], 0, 31)],
    ]);
});

describe('二度押し', function (): void {
    it('2 回送っても、取消と監査は 1 回・返金のジョブは 1 つ。2 回目は知らせを出さずに戻す', function (): void {
        Queue::fake();
        $seed = seed();

        post($seed['token'])->assertStatus(303)->assertSessionHas('notice.text', '取り消しました');
        test()->flushSession();
        post($seed['token'])->assertStatus(303)->assertSessionMissing('notice');

        Queue::assertPushed(RequestRefund::class, 1);
        expect(audits($seed['orderId']))->toHaveCount(1)
            ->and(state($seed['orderId'])['status'])->toBe('CANCELED');
    });

    it('ジョブを本当に回しても（sync）、Stripe に返金を頼むのは 1 回だけ', function (): void {
        $seed = seed();

        post($seed['token'])->assertStatus(303);
        post($seed['token'])->assertStatus(303);

        $this->stripe->assertCalled('createRefund');
        expect($this->stripe->calls('createRefund')[0])->toBe(['orderId' => $seed['orderId'], 'paymentIntentId' => 'pi_test_'.$seed['token']])
            ->and(state($seed['orderId'])['refund_id'])->toStartWith('re_fake_');
    });
});

describe('返金の依頼が通らなくても取消は確定', function (): void {
    it('Stripe が返事をしなくても、CANCELED・返金の手続き中（refund_id なし＝拾い直しの的）のまま 303 で戻す', function (): void {
        $this->stripe->willThrow('createRefund', new StripeTimedOut('返事がありません。'));
        $seed = seed();

        post($seed['token'])->assertStatus(303)->assertSessionHas('notice.text', '取り消しました');

        $this->stripe->assertCalled('createRefund');
        $this->stripe->assertQueueEmpty();
        expect(state($seed['orderId']))->toBe(['status' => 'CANCELED', 'refund_status' => 'PENDING', 'refund_id' => null, 'receipt_no' => 12]);
        show($seed['token'])->assertOk()->assertSee('返金の手続き中');
    });

    it('ジョブを積めなくても（キューの表が無い）、取消は確定のまま 303 で戻す', function (): void {
        config(['queue.default' => 'database', 'queue.connections.database.table' => 'no_such_jobs_table']);
        $seed = seed();

        post($seed['token'])->assertStatus(303)->assertSessionHas('notice.text', '取り消しました');

        expect(state($seed['orderId']))->toBe(['status' => 'CANCELED', 'refund_status' => 'PENDING', 'refund_id' => null, 'receipt_no' => 12])
            ->and(audits($seed['orderId']))->toHaveCount(1);
        $this->stripe->assertNothingCalled();
    });
});

describe('ロックの順と tx', function (): void {
    it('読みの順: 注文を引くのは tx の外の 1 回で、tx の最初の読みはお弁当の日の行の FOR UPDATE、次が注文の行の FOR UPDATE', function (): void {
        Queue::fake();
        $seed = seed();
        // RefreshDatabase の tx が 1 段ある。業務の tx はその中の 2 段目
        $base = DB::transactionLevel();
        $queries = [];

        DB::listen(function (QueryExecuted $query) use (&$queries, $base): void {
            $queries[] = [DB::transactionLevel() > $base, strtolower($query->sql)];
        });

        post($seed['token'])->assertStatus(303);

        $outside = array_values(array_map(static fn (array $q): string => $q[1], array_filter($queries, static fn (array $q): bool => ! $q[0])));
        $inside = array_values(array_map(static fn (array $q): string => $q[1], array_filter($queries, static fn (array $q): bool => $q[0])));

        expect(array_filter($outside, static fn (string $sql): bool => str_contains($sql, 'from `orders`')))->toHaveCount(1)
            ->and($inside[0])->toStartWith('select * from `service_days`')->toEndWith('for update')
            ->and($inside[1])->toStartWith('select * from `orders`')->toEndWith('for update')
            ->and(state($seed['orderId'])['status'])->toBe('CANCELED');
    });

    it('返金のジョブは tx を閉じてから積む（キューの表への書き込みは業務の tx の外）', function (): void {
        config(['queue.default' => 'database']);
        $seed = seed();
        $base = DB::transactionLevel();
        $pushed = [];

        DB::listen(function (QueryExecuted $query) use (&$pushed, $base): void {
            if (str_starts_with(strtolower($query->sql), 'insert into `jobs`')) {
                $pushed[] = DB::transactionLevel() > $base;
            }
        });

        post($seed['token'])->assertStatus(303);

        expect($pushed)->toBe([false])
            ->and((string) DB::table('jobs')->value('payload'))->toContain('RequestRefund');
        $this->stripe->assertNothingCalled();
    });
});

describe('完了画面の取消の欄', function (): void {
    it('期限の内の支払い済みは、取消の期限・返金の文・2 回押す枠のボタン（c1・c2 の字）を、中身と承諾の通知の間に出す（o3）', function (): void {
        $seed = seed(seller: Seller::factory()->create(['legal_name' => '山田 太郎', 'valid_from' => now()->subDay()]));

        $html = (string) show($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<b class="num">2,000</b>',
                '<section class="g-sec g-noprint" aria-labelledby="g-cancel">',
                '<h2 class="section-label" id="g-cancel">取消</h2>',
                '<b class="num">12/2（水）12:00</b> まで。代金の全額をカードに返金します',
                'action="'.route('public.guest.order.cancel', ['token' => $seed['token']]).'"',
                'x-data="confirmTwice" data-label="注文を取り消す" data-confirm="もう一度押すと取り消します"',
                'btn btn--outline',
                'ご注文の承諾のお知らせ',
                '領収書',
            ], false)
            ->assertSee('name="_token"', false)
            ->getContent();

        expect(cancelForms($html, $seed['token']))->toBe(1);
    });

    it('試験の注文は「返金します」を書かない（お金が動かない・o4）', function (): void {
        $seed = seed(['livemode' => false]);

        show($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '試験の注文です（お金は動いていません）',
                '<b class="num">12/2（水）12:00</b> まで</p>',
                'data-label="注文を取り消す"',
            ], false)
            ->assertDontSee('代金の全額をカードに返金します');
    });

    it('取消の欄と「取消と返金」の欄の形（g-sec・g-h2・g-text）は print.css が持つので、試験の注文でも 1 回だけ読む', function (array $order): void {
        $seed = seed(['livemode' => false, ...$order]);

        $html = (string) show($seed['token'])->assertOk()->getContent();

        expect(substr_count($html, '/css/print.css'))->toBe(1)
            ->and($html)->toContain('<section class="g-sec');
    })->with([
        '支払い済み' => [[]],
        '受けた後に取り消した' => [['status' => 'CANCELED', 'refund_status' => 'PENDING']],
    ]);

    it('受けた後に取り消した注文で返金が FAILED なら、注文の売り手の版の連絡先と受取番号を出す（c5）', function (): void {
        $seed = seed(
            ['status' => 'CANCELED', 'refund_status' => 'FAILED', 'refund_id' => 're_test_failed'],
            seller: Seller::factory()->create(['email' => 'help@hirutasu.example', 'valid_from' => now()->subDay()]),
        );
        // 後で足した版の連絡先ではなく、注文の版の連絡先を出す
        Seller::factory()->create(['email' => 'newer@hirutasu.example', 'valid_from' => now()]);

        show($seed['token'])
            ->assertOk()
            ->assertSeeInOrder([
                '<span class="state state--fixed">取消済み</span>',
                '<span class="state state--alert">返金できていません</span>',
                '<p class="g-text">お手数ですが、help@hirutasu.example へこの画面の受取番号（No.12）をお知らせください。運営から返金します。</p>',
            ], false)
            ->assertDontSee('newer@hirutasu.example');
    });

    it('返金済み・返金の手続き中では連絡先の文を出さない', function (string $refundStatus, string $label): void {
        $seed = seed(['status' => 'CANCELED', 'refund_status' => $refundStatus]);

        show($seed['token'])
            ->assertOk()
            ->assertSee('<span class="state state--fixed">'.$label.'</span>', false)
            ->assertDontSee('お手数ですが');
    })->with([
        '返金済み' => ['SUCCEEDED', '返金済み'],
        '返金の手続き中' => ['PENDING', '返金の手続き中'],
    ]);

    it('灰色の字が無い（style 属性が無く、使う class の字の色は灰でない色だけ）', function (array $order, ?string $now): void {
        if ($now !== null) {
            $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
        }

        $seed = seed($order);
        $html = (string) show($seed['token'])->assertOk()->getContent();
        $allowed = ['var(--text-1)', 'var(--text-2)', 'var(--text-3)', 'var(--key-900)', 'var(--key-1000)', 'var(--success)', 'var(--error)', 'var(--white)', 'var(--kakegami-ink)', 'inherit', 'currentcolor'];
        $colors = textColors($html);

        expect($html)->not->toMatch('/\sstyle\s*=/i')
            ->and($colors)->toContain('.g-foot a => var(--key-900)');

        foreach ($colors as $color) {
            expect(in_array(explode(' => ', $color)[1], $allowed, true))->toBeTrue($color);
        }
    })->with([
        '期限の内' => [[], null],
        '期限の後' => [[], '2026-12-02 05:00:00'],
        '取消済み・返金済み' => [['status' => 'CANCELED', 'refund_status' => 'SUCCEEDED'], null],
        '取消済み・返金の失敗' => [['status' => 'CANCELED', 'refund_status' => 'FAILED'], null],
    ]);
});

describe('route', function (): void {
    it('取消は anon_ip・user を先に、guest_order（完了画面のトークン）を後に付ける（表を引く前）', function (): void {
        $route = Route::getRoutes()->getByName('public.guest.order.cancel');

        expect($route?->methods())->toBe(['POST'])
            ->and($route?->uri())->toBe('g/order/{token}/cancel')
            ->and($route?->gatherMiddleware())->toBe(['web', 'throttle:anon_ip', 'throttle:user', 'throttle:guest_order']);
    });

    it('完了画面のトークンごとに数え、取消の POST も画面の GET と同じ数えに入る', function (): void {
        Queue::fake();
        config(['hirutasu.rate_limits.guest_order' => 2, 'hirutasu.rate_limits.anon_ip' => 100]);
        $seed = seed();

        show($seed['token'])->assertOk();
        post($seed['token'])->assertStatus(303);
        post($seed['token'])->assertStatus(429);
    });

    it('オーナーがログインしていても、店の文脈で絞らずにトークンの注文を取り消す', function (): void {
        Queue::fake();
        $seed = seed();
        $owner = KitchenAccount::factory()->create(['kitchen_id' => Kitchen::factory()->create()->id]);
        test()->actingAs($owner, 'kitchen');

        post($seed['token'])->assertStatus(303);

        expect(state($seed['orderId'])['status'])->toBe('CANCELED');
        Queue::assertPushed(RequestRefund::class, 1);
    });
});
