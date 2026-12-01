<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Scopes\KitchenScope;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeGateway;

uses(RefreshDatabase::class);

/*
| 注文者の注文の作成（POST /g/{token}・M3 の計画 PR-8）のうち、入力の誤り（見本 m5）とメニューの画面の「決済へ」（見本 m4）を HTTP で確かめる。
| 作る・断るは OrderCreateTest.php で見る。時刻は同じく 2026-12-02（水）10:28（JST）に止める。受付中の日は 12/3・12/4・12/7・12/8・12/9。
*/

/** 見本の場面の今（JST の 2026-12-02 10:28） */
const ORDER_INPUT_NOW = '2026-12-02 01:28:00';

/**
 * 掲載中の店・現場・QR・今効く売り手の版を置き、QR のトークンと店を返す。
 *
 * @return array{token: string, kitchen: Kitchen}
 */
function orderInputSeed(): array
{
    $kitchen = Kitchen::factory()->create([
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create();
    $token = Tokens::generate();
    SiteQr::factory()->create([
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'token_hash' => app(Tokens::class)->hash($token),
    ]);
    Seller::factory()->create(['valid_from' => now()->subDay()]);

    return ['token' => $token, 'kitchen' => $kitchen];
}

/**
 * 店の品目を 1 つ作る。
 *
 * @param  array<string, mixed>  $attributes
 */
function orderInputItem(Kitchen $kitchen, array $attributes = []): MenuItem
{
    return MenuItem::factory()->create(['kitchen_id' => $kitchen->id, ...$attributes]);
}

/**
 * 今の承諾の文の版（画面が送る値）。
 */
function orderInputConsent(): string
{
    return config()->string('hirutasu.consent.guest_notice_version');
}

/**
 * 送る中身（日付・品目の数・承諾の版）。
 *
 * @param  array<int|string, mixed>  $qty
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function orderInputData(array $qty, string $date = '2026-12-03', array $extra = []): array
{
    return ['service_date' => $date, 'qty' => $qty, 'consent_version' => orderInputConsent(), ...$extra];
}

/**
 * メニュー（12/3 を選んだ画面）から「決済へ」を押す。
 *
 * @param  array<string, mixed>  $data
 */
function orderInputPost(string $token, array $data): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->from('/g/'.$token.'?date=2026-12-03')
        ->post('/g/'.$token, $data);
}

function orderInputOnly(): Order
{
    return Order::query()->withoutGlobalScope(KitchenScope::class)->sole();
}

/**
 * 応答の HTML を DOM に読む。
 */
function orderInputDom(TestResponse $response): HTMLDocument
{
    return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(ORDER_INPUT_NOW, 'UTC'));
    $this->stripe = FakeStripeGateway::install();
});

describe('入力の誤り', function (): void {
    it('数の誤り（JS の無い端末で 120）は、メニューへ戻して打った数を残し、その品目の下に出す（見本 m5）', function (): void {
        $seed = orderInputSeed();
        $karaage = orderInputItem($seed['kitchen'], ['name' => '唐揚げ弁当', 'sort_order' => 0]);
        $sake = orderInputItem($seed['kitchen'], ['name' => '焼き鮭弁当', 'sort_order' => 1]);

        // 戻った画面で誤りを見る（ここで session を読むと、テストの中だけ誤りの束を 2 回組み直して空になるので読まない）
        orderInputPost($seed['token'], orderInputData([$karaage->id => '120', $sake->id => '0']))
            ->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03');

        $dom = orderInputDom($this->get('/g/'.$seed['token'].'?date=2026-12-03')->assertOk());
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
        $seed = orderInputSeed();
        $ids = [orderInputItem($seed['kitchen'])->id, orderInputItem($seed['kitchen'])->id];

        orderInputPost($seed['token'], $data($seed['kitchen'], $ids))
            ->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03')
            ->assertSessionHasErrors([str_replace('{first}', (string) $ids[0], $field) => $message]);

        expect(DB::table('service_days')->count())->toBe(0)
            ->and(DB::table('orders')->count())->toBe(0);
        $this->stripe->assertNothingCalled();
    })->with([
        'どれも 0' => [fn (Kitchen $kitchen, array $ids): array => orderInputData([$ids[0] => '0', $ids[1] => '']), 'qty', 'お弁当の数を入れてください'],
        '数が無い' => [fn (Kitchen $kitchen, array $ids): array => ['service_date' => '2026-12-03', 'consent_version' => orderInputConsent()], 'qty', 'お弁当の数を入れてください'],
        '21 種類' => [function (Kitchen $kitchen, array $ids): array {
            for ($i = count($ids); $i < 21; $i++) {
                $ids[] = orderInputItem($kitchen)->id;
            }

            return orderInputData(array_fill_keys($ids, '1'));
        }, 'qty', '1 回に 20 種類までです'],
        '負の数' => [fn (Kitchen $kitchen, array $ids): array => orderInputData([$ids[0] => '-1']), 'qty.{first}', '1〜99 で入れてください'],
        '数でない字' => [fn (Kitchen $kitchen, array $ids): array => orderInputData([$ids[0] => 'abc']), 'qty.{first}', '1〜99 で入れてください'],
        '小数' => [fn (Kitchen $kitchen, array $ids): array => orderInputData([$ids[0] => '1.5']), 'qty.{first}', '1〜99 で入れてください'],
        '指数の形' => [fn (Kitchen $kitchen, array $ids): array => orderInputData([$ids[0] => '1e1']), 'qty.{first}', '1〜99 で入れてください'],
        '頭に 0 の付いた 100' => [fn (Kitchen $kitchen, array $ids): array => orderInputData([$ids[0] => '0100']), 'qty.{first}', '1〜99 で入れてください'],
        '配列' => [fn (Kitchen $kitchen, array $ids): array => orderInputData([$ids[0] => ['1']]), 'qty.{first}', '1〜99 で入れてください'],
        '品目の鍵が数でない' => [fn (Kitchen $kitchen, array $ids): array => orderInputData(['x' => '1']), 'qty', 'お弁当を選び直してください'],
        '日付の形が違う' => [fn (Kitchen $kitchen, array $ids): array => orderInputData([$ids[0] => '1'], '2026-12-3'), 'service_date', 'お弁当の日を選び直してください'],
        '無い日付' => [fn (Kitchen $kitchen, array $ids): array => orderInputData([$ids[0] => '1'], '2026-02-30'), 'service_date', 'お弁当の日を選び直してください'],
        '日付が無い' => [fn (Kitchen $kitchen, array $ids): array => ['qty' => [$ids[0] => '1'], 'consent_version' => orderInputConsent()], 'service_date', 'お弁当の日を選び直してください'],
        '承諾の版が古い' => [fn (Kitchen $kitchen, array $ids): array => orderInputData([$ids[0] => '1'], extra: ['consent_version' => '2026-11-old']), 'consent_version', '内容を確かめて、もう一度「決済へ」を押してください'],
        '承諾の版が無い' => [fn (Kitchen $kitchen, array $ids): array => ['service_date' => '2026-12-03', 'qty' => [$ids[0] => '1']], 'consent_version', '内容を確かめて、もう一度「決済へ」を押してください'],
    ]);

    it('開けない QR は、入力が誤っていても入力を見ずに一律 404 で、何も作らない（D-42）', function (Closure $data): void {
        $seed = orderInputSeed();
        $item = orderInputItem($seed['kitchen']);
        $body = $data($item->id);

        orderInputPost(Tokens::generate(), $body)->assertNotFound()->assertSessionHasNoErrors();

        // 開ける QR なら同じ入力は誤りでメニューへ戻す（差は QR を開けるかどうかだけ）
        orderInputPost($seed['token'], $body)->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03')->assertSessionHasErrors();

        expect(DB::table('service_days')->count())->toBe(0)
            ->and(DB::table('orders')->count())->toBe(0);
        $this->stripe->assertNothingCalled();
    })->with([
        '日付の形が違う' => [fn (int $id): array => orderInputData([$id => '1'], 'x')],
        '数が 120' => [fn (int $id): array => orderInputData([$id => '120'])],
        '承諾の版が無い' => [fn (int $id): array => ['service_date' => '2026-12-03', 'qty' => [$id => '1']]],
    ]);

    it('直前の URL が無い（Referer も session も無い）ときも、誤りは / でなくその QR のメニューへ戻す', function (string $date, string $query): void {
        $seed = orderInputSeed();
        $item = orderInputItem($seed['kitchen']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->post('/g/'.$seed['token'], orderInputData([$item->id => '120'], $date))
            ->assertRedirect('/g/'.$seed['token'].$query)
            ->assertSessionHasErrors();

        $this->stripe->assertNothingCalled();
    })->with([
        '送った日の形が正しい（その日を選ぶ）' => ['2026-12-04', '?date=2026-12-04'],
        '送った日の形が違う（日を付けない）' => ['2026-02-30', ''],
    ]);

    it('1〜99 と 20 種類ちょうどは通る', function (): void {
        $seed = orderInputSeed();
        $qty = [];

        for ($i = 0; $i < 20; $i++) {
            $qty[orderInputItem($seed['kitchen'], ['unit_price' => 100])->id] = $i === 0 ? '99' : '1';
        }

        orderInputPost($seed['token'], orderInputData($qty))->assertStatus(303);

        expect(OrderLine::query()->count())->toBe(20)
            ->and(orderInputOnly()->amount)->toBe(100 * 99 + 100 * 19);
    });

    it('頭に 0 の付いた数は数として読む（欄の初めの 0 に打ち足した \'05\' は 5・\'00\' は選んでいない）', function (): void {
        $seed = orderInputSeed();
        $karaage = orderInputItem($seed['kitchen'], ['unit_price' => 600]);
        $sake = orderInputItem($seed['kitchen'], ['unit_price' => 700]);

        orderInputPost($seed['token'], orderInputData([$karaage->id => '05', $sake->id => '00']))->assertStatus(303);

        $lines = OrderLine::query()->get()->map(fn (OrderLine $line): array => [$line->menu_item_id, $line->quantity])->all();

        expect($lines)->toBe([[$karaage->id, 5]])
            ->and(orderInputOnly()->amount)->toBe(600 * 5)
            ->and($this->stripe->calls('createCheckoutSession')[0]['lineItems'][0]['quantity'] ?? null)->toBe(5);
    });
});

describe('メニューの画面', function (): void {
    it('「決済へ」の form は今の URL へ送り（トークンを書かない）、日付・承諾の版を持ち、数の欄はその form に入る', function (): void {
        $seed = orderInputSeed();
        $item = orderInputItem($seed['kitchen']);

        $response = $this->get('/g/'.$seed['token'].'?date=2026-12-04')->assertOk();
        $dom = orderInputDom($response);
        $form = $dom->getElementById('g-order');

        expect($form?->getAttribute('method'))->toBe('POST')
            ->and($form?->getAttribute('action'))->toBe('')
            ->and($dom->querySelector('#g-order input[name="service_date"]')?->getAttribute('value'))->toBe('2026-12-04')
            ->and($dom->querySelector('#g-order input[name="consent_version"]')?->getAttribute('value'))->toBe(orderInputConsent())
            ->and($dom->querySelector('#g-order input[name="_token"]'))->not->toBeNull()
            ->and($dom->querySelector('input[name="qty['.$item->id.']"]')?->getAttribute('form'))->toBe('g-order')
            ->and(trim((string) $dom->querySelector('#g-order button[type="submit"]')?->textContent))->toContain('決済へ');

        $response->assertDontSee($seed['token'], false);
    });

    it('断って戻ったメニューは、上に理由を出し、近い受付中の日を選ぶ（見本 m4）。灰色の字が無い', function (): void {
        $seed = orderInputSeed();
        $item = orderInputItem($seed['kitchen']);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 02:46:00', 'UTC'));

        $response = orderInputPost($seed['token'], orderInputData([$item->id => '1']));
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
            // GuestEntryTest と同じ許しの一覧（--gray-900 は字の色の #1a1a1a。--text-1〜3 は --gray-900 と同じ字の色）
            expect($color)->toBeIn(['var(--gray-900)', 'var(--text-1)', 'var(--text-2)', 'var(--text-3)', 'var(--key-900)', 'var(--key-1000)', 'var(--success)', 'var(--error)', 'var(--white)', 'var(--kakegami-ink)', 'inherit', 'currentcolor']);
        }
    });
});
