<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| QR のトークンを 16 字にした形（docs/plan/url-design.md §3 の H）を HTTP で確かめる。
| - 16 字のトークンは、頭だけ・全部を大文字にして開いても入口が開く（照合の前に小文字にそろえる）。
|   出した札が 16 字か・DB がハッシュだけか・札の字は tests/Feature/Ops/SiteQrTest.php で見る。
| - QR のトークンごとのレート制限（guest_qr）も小文字にそろえて数える（大小を変えても同じ数え）。
| - 16 字の形でない字（0 o 1 l・記号・長さ違い）は、ハッシュが合っても一律 404。
| - 16 字にする前に出した 32 字のトークンは、そのまま開く（刷り直さずに使える）。大小は区別する。
| - 完了画面（/g/order/{token}）のトークンは 32 字のまま。16 字の形は受けず、小文字にもそろえない。
*/

/**
 * 掲載中の店・現場・今効く売り手の版を置く（QR はまだ無い）。
 *
 * @return array{kitchen: Kitchen, site: Site}
 */
function qrTokenSeed(): array
{
    $kitchen = Kitchen::factory()->create([
        'name' => 'おんたけ弁当',
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create(['name' => '福島 庁舎改修現場']);
    Seller::factory()->create(['trade_name' => '昼タス', 'valid_from' => now()->subDay()]);

    return ['kitchen' => $kitchen, 'site' => $site];
}

/** 店と現場の組に、そのトークンのハッシュで QR を置く */
function qrTokenPlace(array $seed, string $token): SiteQr
{
    return SiteQr::factory()->create([
        'site_id' => $seed['site']->id,
        'kitchen_id' => $seed['kitchen']->id,
        'token_hash' => app(Tokens::class)->hash($token),
    ]);
}

function qrTokenGet(string $token, string $ip = '203.0.113.10'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->get('/g/'.$token);
}

/** 頭から見て最初の英字を 1 字だけ大文字にする（スマホの自動の大文字。頭が数字のときも空振りしない） */
function qrTokenUpperFirstLetter(string $token): string
{
    return (string) preg_replace_callback('/[a-z]/', fn (array $m): string => strtoupper($m[0]), $token, 1);
}

/** 小文字を含む 32 字の古い形のトークン（大小を入れ替えると別の字になる物） */
function qrTokenLegacy(): string
{
    do {
        $token = Tokens::generate();
    } while (preg_match('/[a-z]/', $token) !== 1);

    return $token;
}

/**
 * 完了画面のトークンで引ける注文を 1 件置く（列は OrderStatusTest の置き方にそろえる）。
 */
function qrTokenOrder(array $seed, string $accessToken): void
{
    // 注文は現場 × 店の QR の組を指す（複合 FK）。QR のトークンはこの試験で使わない
    SiteQr::factory()->create(['site_id' => $seed['site']->id, 'kitchen_id' => $seed['kitchen']->id]);

    $dayId = DB::table('service_days')->insertGetId([
        'kitchen_id' => $seed['kitchen']->id,
        'service_date' => '2026-12-03',
        'cutoff_at' => '2026-12-02 03:00:00.000000',
        'created_at' => '2026-12-02 01:00:00.000000',
        'updated_at' => '2026-12-02 01:00:00.000000',
    ]);

    DB::table('orders')->insert([
        'service_day_id' => $dayId,
        'site_id' => $seed['site']->id,
        'kitchen_id' => $seed['kitchen']->id,
        'hold_expires_at' => '2026-12-02 01:40:00.000000',
        'livemode' => true,
        'amount' => 650,
        'site_name_snapshot' => $seed['site']->name,
        'site_prefecture_snapshot' => $seed['site']->prefecture,
        'site_address_snapshot' => $seed['site']->address,
        'seller_id' => Seller::query()->sole()->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'access_token_hash' => app(Tokens::class)->hash($accessToken),
        'notice_consent_version' => '2026-12-01',
        'created_at' => '2026-12-02 01:30:00.000000',
        'updated_at' => '2026-12-02 01:30:00.000000',
    ]);
}

beforeEach(function (): void {
    config(['hirutasu.launched' => false]);
});

describe('今出す 16 字のトークン', function (): void {
    it('大文字にして開いても入口が開く（:dataset）', function (callable $typed, bool $changed): void {
        $seed = qrTokenSeed();
        $token = Tokens::generateQr();
        qrTokenPlace($seed, $token);

        // 大文字にした字が、元の字と違うこと（空振りしていない）
        expect($typed($token) !== $token)->toBe($changed);

        qrTokenGet($typed($token))
            ->assertOk()
            ->assertSee('<h1>福島 庁舎改修現場</h1>', false);
    })->with([
        'そのまま' => [fn (string $token): string => $token, false],
        '頭の英字だけ大文字（スマホの自動の大文字）' => [fn (string $token): string => qrTokenUpperFirstLetter($token), true],
        '全部大文字' => [fn (string $token): string => strtoupper($token), true],
    ]);

    it('QR のトークンごとの数え（guest_qr）は、大小を変えても同じ数えに入る', function (): void {
        config(['hirutasu.rate_limits.guest_qr' => 2, 'hirutasu.rate_limits.anon_ip' => 100]);
        $seed = qrTokenSeed();
        $token = Tokens::generateQr();
        qrTokenPlace($seed, $token);

        qrTokenGet($token, '203.0.113.1')->assertOk();
        qrTokenGet(qrTokenUpperFirstLetter($token), '203.0.113.2')->assertOk();

        qrTokenGet(strtoupper($token), '203.0.113.3')->assertStatus(429);
        qrTokenGet(qrTokenUpperFirstLetter($token), '203.0.113.4')->assertStatus(429);
        qrTokenGet($token, '203.0.113.5')->assertStatus(429);
    });

    it('16 字の形でない字は、ハッシュが合っても一律 404', function (string $token): void {
        $seed = qrTokenSeed();
        // 小文字にそろえた字のハッシュを置いても開かない（大文字の O・L は小文字にすると外した字になる）
        qrTokenPlace($seed, strtolower($token));

        qrTokenGet($token)->assertNotFound();
    })->with([
        '0 を含む' => ['abcdefghijkmnpq0'],
        'o を含む' => ['abcdefghijkmnpqo'],
        '1 を含む' => ['abcdefghijkmnpq1'],
        'l を含む' => ['abcdefghijkmnpql'],
        '大文字の O' => ['ABCDEFGHIJKMNPQO'],
        '大文字の L' => ['ABCDEFGHIJKMNPQL'],
        '記号を含む' => ['abcdefghijkmnpq-'],
        '15 字' => ['abcdefghijkmnpq'],
        '17 字' => ['abcdefghijkmnpqrs'],
    ]);
});

describe('16 字にする前に出した 32 字のトークン', function (): void {
    it('そのままなら開く。大小を入れ替えると開かない（小文字にそろえない）', function (): void {
        $seed = qrTokenSeed();
        $token = qrTokenLegacy();
        qrTokenPlace($seed, $token);

        qrTokenGet($token)->assertOk()->assertSee('<h1>福島 庁舎改修現場</h1>', false);
        qrTokenGet(strtoupper($token))->assertNotFound();
    });
});

describe('完了画面のトークン（32 字のまま）', function (): void {
    it('32 字のトークンで開き、大小を入れ替えると 404（小文字にそろえない）', function (): void {
        $seed = qrTokenSeed();
        $token = qrTokenLegacy();
        qrTokenOrder($seed, $token);

        $this->get('/g/order/'.$token)->assertOk();
        $this->get('/g/order/'.strtoupper($token))->assertNotFound();
    });

    it('16 字の QR の形のトークンは、ハッシュが合っても 404', function (): void {
        $seed = qrTokenSeed();
        $token = Tokens::generateQr();
        qrTokenOrder($seed, $token);

        $this->get('/g/order/'.$token)->assertNotFound();
        $this->get('/g/order/'.$token.'/status')->assertNotFound();
    });
});
