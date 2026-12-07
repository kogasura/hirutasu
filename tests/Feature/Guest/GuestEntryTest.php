<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use App\Support\StateWrites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| 注文者の入口（G-01・/g/{token}・設計書 §11-1・§13-2・M3 の計画 PR-7a）を HTTP で確かめる。ログインしない。
| 開ける QR の核（現場名・店・販売と調理の行・noindex）・止めた QR や店と売り手の版が無いは一律 404・
| レート制限（QR のトークンごと・でたらめなトークンは IP・middleware の順）を見る。
| 形の悪いトークンの一律 404 と灰色の字は Guard（RouteCoverage・ViewRules）が全部の画面で見る。
*/

/**
 * 掲載中の店・現場・QR・売り手の版を置き、QR のトークンを返す。
 * 売り手の版は足すだけで消せないので、置き方を $seller で選ぶ（今効く版・版なし・先の日から使う版）。
 *
 * @param  'current'|'none'|'future'  $seller
 * @return array{token: string, qr: SiteQr, site: Site, kitchen: Kitchen}
 */
function guestEntrySeed(string $seller = 'current'): array
{
    $kitchen = Kitchen::factory()->create([
        'name' => 'おんたけ弁当',
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    // 販売と調理の行は申込みの内容の中に出るので、品目を 1 つ置く（中身は GuestMenuTest で見る）
    MenuItem::factory()->create(['kitchen_id' => $kitchen->id]);
    $site = Site::factory()->create(['name' => '福島 庁舎改修現場']);
    $token = Tokens::generate();
    $qr = SiteQr::factory()->create([
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'token_hash' => app(Tokens::class)->hash($token),
    ]);

    match ($seller) {
        'current' => Seller::factory()->create(['trade_name' => '昼タス', 'valid_from' => now()->subDay()]),
        'future' => Seller::factory()->create(['trade_name' => '昼タス', 'valid_from' => now()->addDay()]),
        'none' => null,
    };

    return ['token' => $token, 'qr' => $qr, 'site' => $site, 'kitchen' => $kitchen];
}

function guestEntryGet(string $token, string $ip = '203.0.113.10'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->get('/g/'.$token);
}

describe('開ける QR', function (): void {
    it('トライアルの間は、いちばん上に試験中の帯を出し、現場名・店・販売と調理の行・表記とプライバシーを出す', function (): void {
        config(['hirutasu.launched' => false]);
        $seed = guestEntrySeed();

        guestEntryGet($seed['token'])
            ->assertOk()
            ->assertSee('<title>福島 庁舎改修現場｜昼タス</title>', false)
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertSeeInOrder([
                '<p class="g-trial">',
                '試験中（お金は動きません）',
                '<p class="g-brand">昼タス</p>',
                '<h1>福島 庁舎改修現場</h1>',
                '<p class="g-maker">調理・お届け：おんたけ弁当</p>',
                '<p class="g-seller">販売：昼タス／調理・お届け：おんたけ弁当</p>',
                'href="'.route('public.guest.legal').'">特定商取引法に基づく表記</a>',
                'href="'.route('public.guest.privacy').'">プライバシー</a>',
            ], false)
            // トークンを画面に出さない
            ->assertDontSee($seed['token'], false);
    });

    it('販売の行は今効いている売り手の版の屋号を出す', function (): void {
        $seed = guestEntrySeed();
        Seller::factory()->create(['trade_name' => '昼タス木曽', 'valid_from' => now()->subHour()]);
        Seller::factory()->create(['trade_name' => '先の屋号', 'valid_from' => now()->addDay()]);

        guestEntryGet($seed['token'])
            ->assertOk()
            ->assertSee('販売：昼タス木曽／調理・お届け：おんたけ弁当')
            ->assertDontSee('先の屋号');
    });
});

describe('一律 404', function (): void {
    it('止めた QR・止めた店・売り手の版が無いは、知らないトークンと同じ本文の 404', function (Closure $break, string $seller = 'current'): void {
        $seed = guestEntrySeed($seller);
        // 知らないトークン（形は合う）の 404 の本文。知らないトークンが 404 になることは、ここで全部の行で見る
        $expected = (string) guestEntryGet(Tokens::generate())->assertNotFound()->getContent();

        $token = $break($seed);
        $response = guestEntryGet($token)->assertNotFound();

        expect((string) $response->getContent())->toBe($expected)
            ->and((string) $response->getContent())->not->toContain('福島 庁舎改修現場')
            ->not->toContain('おんたけ弁当');
    })->with([
        '止めた QR' => [function (array $seed): string {
            $seed['qr']->forceFill(['token_hash' => null])->save();

            return $seed['token'];
        }],
        '止めた店' => [function (array $seed): string {
            StateWrites::run(fn () => $seed['kitchen']->forceFill(['status' => KitchenStatus::Suspended, 'suspended_at' => now()])->save());

            return $seed['token'];
        }],
        '売り手の版が無い' => [fn (array $seed): string => $seed['token'], 'none'],
    ]);
});

describe('レート制限', function (): void {
    it('QR のトークンごとに数える（IP が違っても同じ QR の数えに入る）', function (): void {
        config(['hirutasu.rate_limits.guest_qr' => 3, 'hirutasu.rate_limits.anon_ip' => 100]);
        $seed = guestEntrySeed();

        foreach (['203.0.113.1', '203.0.113.2', '203.0.113.3'] as $ip) {
            guestEntryGet($seed['token'], $ip)->assertOk();
        }

        guestEntryGet($seed['token'], '203.0.113.4')->assertStatus(429);
        // 別の QR の数えは別
        guestEntryGet(Tokens::generate(), '203.0.113.4')->assertNotFound();
    });

    it('でたらめなトークンは毎回別の数えになるので、IP で止まる', function (): void {
        config(['hirutasu.rate_limits.guest_qr' => 100, 'hirutasu.rate_limits.anon_ip' => 3]);
        guestEntrySeed();

        for ($i = 0; $i < 3; $i++) {
            guestEntryGet(Tokens::generate())->assertNotFound();
        }

        guestEntryGet(Tokens::generate())->assertStatus(429);
        // 別の IP は止まらない
        guestEntryGet(Tokens::generate(), '198.51.100.7')->assertNotFound();
    });

    it('/g/{token} は anon_ip・user を先に、guest_qr を後に付ける', function (): void {
        $route = Route::getRoutes()->getByName('public.guest.menu');

        expect($route?->gatherMiddleware())->toBe(['web', 'throttle:anon_ip', 'throttle:user', 'throttle:guest_qr']);
    });
});
