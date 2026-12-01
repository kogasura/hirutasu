<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Models\Operator;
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
| 注文者の入口（G-01・/g/{token}・設計書 §11-1・§13-2・M3 の計画 PR-7a）を HTTP で確かめる。ログインしない。
| 開ける QR の枠（試験中の帯・現場名・店・販売と調理の行・表記とプライバシー）・
| 一律 404 の 5 つ（知らないトークン・止めた QR・止めた現場・掲載中でない店・売り手の版が無い）が同じ本文・
| レート制限（IP かログインした人 → QR のトークン・表を引く前）・灰色の字が無いことを見る。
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

/**
 * app.css の規則のうち、ページで使う class を含む物の color の値。注釈は外して見る。
 *
 * @return list<string> 「セレクタ => 値」
 */
function guestEntryTextColors(string $html): array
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

    it('販売を始めた後は試験中の帯を出さず、トークンの URL なので <meta> と X-Robots-Tag の noindex は付け続ける', function (): void {
        config(['hirutasu.launched' => true]);
        $seed = guestEntrySeed();

        guestEntryGet($seed['token'])
            ->assertOk()
            ->assertSee('<h1>福島 庁舎改修現場</h1>', false)
            ->assertDontSee('g-trial', false)
            ->assertDontSee('試験中')
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertHeader('X-Robots-Tag', 'noindex');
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
    it('知らないトークン・止めた QR・止めた現場・掲載中でない店・売り手の版が無いは、どれも同じ本文の 404', function (Closure $break, string $seller = 'current'): void {
        $seed = guestEntrySeed($seller);
        // 知らないトークン（形は合う）の 404 の本文。知らないトークンが 404 になることは、ここで全部の行で見る
        $expected = (string) guestEntryGet(Tokens::generate())->assertNotFound()->getContent();

        $token = $break($seed);
        $response = guestEntryGet($token)->assertNotFound();

        expect((string) $response->getContent())->toBe($expected)
            ->and((string) $response->getContent())->not->toContain('福島 庁舎改修現場')
            ->not->toContain('おんたけ弁当');
    })->with([
        '形の違うトークン（31 字）' => [fn (array $seed): string => substr($seed['token'], 0, 31)],
        '形の違うトークン（33 字）' => [fn (array $seed): string => $seed['token'].'A'],
        '止めた QR' => [function (array $seed): string {
            $seed['qr']->forceFill(['token_hash' => null])->save();

            return $seed['token'];
        }],
        '止めた現場' => [function (array $seed): string {
            $seed['site']->forceFill(['stopped_at' => now()])->save();

            return $seed['token'];
        }],
        '公開を下ろした店' => [function (array $seed): string {
            StateWrites::run(fn () => $seed['kitchen']->forceFill(['published_at' => null])->save());

            return $seed['token'];
        }],
        '止めた店' => [function (array $seed): string {
            StateWrites::run(fn () => $seed['kitchen']->forceFill(['status' => KitchenStatus::Suspended, 'suspended_at' => now()])->save());

            return $seed['token'];
        }],
        '始める前の店' => [function (array $seed): string {
            StateWrites::run(fn () => $seed['kitchen']->forceFill(['status' => KitchenStatus::Draft, 'approved_via' => null, 'published_at' => null])->save());

            return $seed['token'];
        }],
        '消した店' => [function (array $seed): string {
            StateWrites::run(fn () => $seed['kitchen']->delete());

            return $seed['token'];
        }],
        '売り手の版が無い' => [fn (array $seed): string => $seed['token'], 'none'],
        '売り手の版が先の日から' => [fn (array $seed): string => $seed['token'], 'future'],
    ]);

    it('トークンを 1 字替えるか大文字と小文字を替えると 404（完全に一致したときだけ開く）', function (): void {
        $seed = guestEntrySeed();
        $last = $seed['token'][31];

        guestEntryGet(substr($seed['token'], 0, 31).($last === 'A' ? 'B' : 'A'))->assertNotFound();
        guestEntryGet(strtolower($seed['token']) !== $seed['token'] ? strtolower($seed['token']) : strtoupper($seed['token']))->assertNotFound();
        guestEntryGet($seed['token'])->assertOk();
    });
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

    it('ログインした要求でも、でたらめなトークンは止まる（anon_ip の代わりに user で数える）', function (string $guard): void {
        config(['hirutasu.rate_limits.guest_qr' => 100, 'hirutasu.rate_limits.anon_ip' => 100, 'hirutasu.rate_limits.user' => 3]);
        $seed = guestEntrySeed();
        $user = $guard === 'kitchen'
            ? KitchenAccount::factory()->create(['kitchen_id' => $seed['kitchen']->id])
            : Operator::factory()->create();
        test()->actingAs($user, $guard);

        for ($i = 0; $i < 3; $i++) {
            guestEntryGet(Tokens::generate())->assertNotFound();
        }

        guestEntryGet(Tokens::generate())->assertStatus(429);
        // 同じ人なら IP を替えても止まる（IP でなく人で数える）
        guestEntryGet(Tokens::generate(), '198.51.100.7')->assertStatus(429);
    })->with(['オーナー' => 'kitchen', '運営者' => 'operator']);

    it('IP を先に数える。1 つの IP で止まった要求は QR の数えを使わない', function (): void {
        config(['hirutasu.rate_limits.guest_qr' => 4, 'hirutasu.rate_limits.anon_ip' => 2]);
        $seed = guestEntrySeed();

        guestEntryGet($seed['token'], '203.0.113.1')->assertOk();
        guestEntryGet($seed['token'], '203.0.113.1')->assertOk();

        for ($i = 0; $i < 5; $i++) {
            guestEntryGet($seed['token'], '203.0.113.1')->assertStatus(429);
        }

        // QR の数えは 2 だけ進んでいる。別の IP からあと 2 回開ける
        guestEntryGet($seed['token'], '203.0.113.2')->assertOk();
        guestEntryGet($seed['token'], '203.0.113.2')->assertOk();
        guestEntryGet($seed['token'], '203.0.113.3')->assertStatus(429);
    });

    it('止まった要求は表を引かない（レート制限は表を引く前）', function (): void {
        config(['hirutasu.rate_limits.guest_qr' => 1, 'hirutasu.rate_limits.anon_ip' => 100]);
        $seed = guestEntrySeed();

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $tables = function () use (&$queries): array {
            return array_values(array_filter(
                $queries,
                fn (string $sql): bool => preg_match('/\b(site_qrs|sites|kitchens|sellers)\b/', $sql) === 1,
            ));
        };

        // 通った要求は表を引く（下の検査が何も見ずに通らないように）
        guestEntryGet($seed['token'])->assertOk();
        expect($tables())->not->toBe([]);

        $queries = [];
        guestEntryGet($seed['token'])->assertStatus(429);

        expect($tables())->toBe([]);
    });

    it('/g/{token} は anon_ip・user を先に、guest_qr を後に付ける', function (): void {
        $route = Route::getRoutes()->getByName('public.guest.menu');

        expect($route?->gatherMiddleware())->toBe(['web', 'throttle:anon_ip', 'throttle:user', 'throttle:guest_qr']);
    });
});

describe('画面の決まり', function (): void {
    it('灰色の字が無い（style 属性が無く、使う class の字の色は灰でない色だけ）', function (bool $launched): void {
        config(['hirutasu.launched' => $launched]);
        $seed = guestEntrySeed();
        // 写真のある品目も描かせる
        MenuItemImage::factory()->forItem(MenuItem::factory()->create(['kitchen_id' => $seed['kitchen']->id]))->create();

        $html = (string) guestEntryGet($seed['token'])->assertOk()->getContent();

        // --gray-900 は字の色（#1a1a1a・灰ではない）。「決済へ」の塗りのボタンの押せない形が使う
        $allowed = ['var(--gray-900)', 'var(--text-1)', 'var(--text-2)', 'var(--text-3)', 'var(--key-900)', 'var(--key-1000)', 'var(--success)', 'var(--error)', 'var(--white)', 'var(--kakegami-ink)', 'inherit', 'currentcolor'];

        $colors = guestEntryTextColors($html);

        expect($html)->not->toMatch('/\sstyle\s*=/i')
            // 何も見ずに通らないように（下のリンク・日のリンク・数量のボタン・掛け紙の帯の字の色は必ず当たる）
            ->and($colors)->toContain('.g-foot a => var(--key-900)')
            ->toContain('.g-day => var(--text-1)')
            ->toContain('.g-qty-btn => var(--key-900)')
            ->toContain('.kakegami => var(--kakegami-ink)');

        if (! $launched) {
            expect($colors)->toContain('.g-trial => var(--white)');
        }

        foreach ($colors as $color) {
            expect(in_array(explode(' => ', $color)[1], $allowed, true))->toBeTrue($color);
        }
    })->with(['トライアル' => false, '販売を始めた後' => true]);
});
