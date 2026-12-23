<?php

declare(strict_types=1);

use App\Http\Requests\Ops\LoginRequest;
use App\Models\Operator;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\Support\TrustedDeviceCookie;

uses(RefreshDatabase::class);

// 運営者のログイン・ログアウト（設計書 §11-5・§11-4 の 9）。
// CSRF の検査（テストの中では本体が外す）は tests/Guard/RouteCoverageTest.php が route の一覧で見る。
// 入れることを見るテストは、信じた端末の cookie を付けて送る（新しい端末の確認コードは LoginCodeTest・D-105）。

/**
 * ログインの画面を開いてから（CSRF の token をセッションに入れる）、メールとパスワードを送る。
 *
 * @param  array<string, string>  $extra
 */
function opsLogin(string $email, string $password, array $extra = []): TestResponse
{
    test()->get('/ops/login')->assertOk();

    return test()->post('/ops/login', [
        '_token' => session()->token(),
        'email' => $email,
        'password' => $password,
        ...$extra,
    ]);
}

it('見出しと題は「運営者ログイン」で、お店のログインへのリンクがある', function (): void {
    $dom = HTMLDocument::createFromString((string) $this->get('/ops/login')->assertOk()->getContent(), LIBXML_NOERROR);

    expect(trim((string) $dom->querySelector('h1')?->textContent))->toBe('運営者ログイン')
        ->and(trim((string) $dom->querySelector('title')?->textContent))->toBe('運営者ログイン｜ひるたす')
        ->and(trim((string) $dom->querySelector('a[href="'.route('public.kitchen.login').'"]')?->textContent))->toBe('お店の方のログインはこちら');
});

it('正しいメールとパスワードで入り、last_login_at を立てて現場の一覧へ行く', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    $this->withCookies(TrustedDeviceCookie::for($operator));
    $this->freezeTime();

    opsLogin('ops@hirutasu.example.jp', 'password')->assertRedirect(route('ops.sites.index'));

    $this->assertAuthenticatedAs($operator, 'operator');
    $this->assertGuest('kitchen');
    expect($operator->refresh()->last_login_at?->equalTo(CarbonImmutable::now('UTC')))->toBeTrue();
});

it('メールは前後の空白と大小を見ない', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    $this->withCookies(TrustedDeviceCookie::for($operator));

    opsLogin('  OPS@Hirutasu.Example.JP　', 'password')->assertRedirect(route('ops.sites.index'));

    $this->assertAuthenticatedAs($operator, 'operator');
});

it('ログインするとセッションの id が変わる。失敗では変わらない', function (): void {
    $this->withCookies(TrustedDeviceCookie::for(Operator::factory()->create(['email' => 'ops@hirutasu.example.jp'])));

    // テストの要求は cookie を持ち越さないので、セッションの cookie を名指しで送る
    $this->get('/ops/login')->assertOk();
    $before = session()->getId();

    $this->withCookie((string) config('session.cookie'), $before)->post('/ops/login', [
        '_token' => session()->token(),
        'email' => 'ops@hirutasu.example.jp',
        'password' => 'wrong-password',
    ])->assertRedirect(route('public.ops.login'));
    expect(session()->getId())->toBe($before);

    $this->withCookie((string) config('session.cookie'), $before)->post('/ops/login', [
        '_token' => session()->token(),
        'email' => 'ops@hirutasu.example.jp',
        'password' => 'password',
    ])->assertRedirect(route('ops.sites.index'));
    expect(session()->getId())->not->toBe($before);
});

it('remember を送っても「ログインしたまま」の cookie を出さず、remember_token も変えない', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    $this->withCookies(TrustedDeviceCookie::for($operator));
    $rememberToken = $operator->remember_token;

    $response = opsLogin('ops@hirutasu.example.jp', 'password', ['remember' => 'on'])
        ->assertRedirect(route('ops.sites.index'));

    $recaller = Auth::guard('operator')->getRecallerName();
    $response->assertCookieMissing($recaller);
    expect(Auth::guard('operator')->viaRemember())->toBeFalse()
        ->and($operator->refresh()->remember_token)->toBe($rememberToken);
});

it('失敗はどれも同じ文で、入れない（:dataset）', function (Closure $arrange, string $email, string $password): void {
    $arrange();

    opsLogin($email, $password)
        ->assertRedirect(route('public.ops.login'))
        ->assertSessionHasErrors(['email' => LoginRequest::FAILED])
        ->assertSessionHasInput('email', $email);

    $this->assertGuest('operator');
    expect(Operator::query()->whereNotNull('last_login_at')->count())->toBe(0);
})->with([
    'パスワードが違う' => [fn () => Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']), 'ops@hirutasu.example.jp', 'wrong-password'],
    'メールが無い' => [fn () => Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']), 'nobody@hirutasu.example.jp', 'password'],
    '止めた人' => [fn () => Operator::factory()->create(['email' => 'ops@hirutasu.example.jp', 'disabled_at' => now()]), 'ops@hirutasu.example.jp', 'password'],
    // password_set_at が null でも、パスワードが合えば通る形の行で確かめる
    '招待しただけの人' => [fn () => Operator::factory()->create(['email' => 'ops@hirutasu.example.jp', 'password_set_at' => null]), 'ops@hirutasu.example.jp', 'password'],
]);

it('DB の照合が同じと見る別の字のメールは、正しいパスワードでも同じ文で入れない', function (): void {
    $operator = Operator::factory()->create(['email' => 'operator@example.test']);
    $this->withCookies(TrustedDeviceCookie::for($operator));

    opsLogin('ōperator@example.test', 'password')
        ->assertRedirect(route('public.ops.login'))
        ->assertSessionHasErrors(['email' => LoginRequest::FAILED]);

    $this->assertGuest('operator');
});

it('同じメールと IP で 1 分に上限の回数を超えると 429 で断る', function (): void {
    Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    $limit = config()->integer('hirutasu.rate_limits.login');

    for ($i = 0; $i < $limit; $i++) {
        opsLogin('ops@hirutasu.example.jp', 'wrong-password')->assertRedirect(route('public.ops.login'));
    }

    // 上限を超えた回は、正しいパスワードでも入れない
    opsLogin('ops@hirutasu.example.jp', 'password')->assertStatus(429);
    $this->assertGuest('operator');

    // 別のメールは数えが別
    $this->withCookies(TrustedDeviceCookie::for(Operator::factory()->create(['email' => 'other@hirutasu.example.jp'])));
    opsLogin('other@hirutasu.example.jp', 'password')->assertRedirect(route('ops.sites.index'));
});

it('ログアウトすると運営者の組に入れず、セッションも作り直す', function (): void {
    $this->withCookies(TrustedDeviceCookie::for(Operator::factory()->create(['email' => 'ops@hirutasu.example.jp'])));

    opsLogin('ops@hirutasu.example.jp', 'password')->assertRedirect(route('ops.sites.index'));
    $this->assertAuthenticated('operator');
    $before = session()->getId();

    $this->withCookie((string) config('session.cookie'), $before)
        ->post('/ops/logout', ['_token' => session()->token()])
        ->assertRedirect(route('public.ops.login'));

    $this->assertGuest('operator');
    expect(session()->getId())->not->toBe($before);
});
