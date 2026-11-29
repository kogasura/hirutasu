<?php

declare(strict_types=1);

use App\Http\Requests\Ops\LoginRequest;
use App\Models\Operator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// 運営者のログイン・ログアウト（設計書 §11-5・§11-4 の 9）。
// CSRF の検査（テストの中では本体が外す）は tests/Guard/RouteCoverageTest.php が route の一覧で見る。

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

it('ログインの画面は、メールとパスワードだけで「ログインしたまま」を出さない', function (): void {
    $this->get('/ops/login')
        ->assertOk()
        ->assertSee('name="email"', false)
        ->assertSee('name="password"', false)
        ->assertSee('action="'.route('public.ops.login.store').'"', false)
        ->assertDontSee('remember')
        ->assertSee(route('public.ops.forgot'), false);
});

it('正しいメールとパスワードで入り、last_login_at を立てて /ops へ行く', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    $this->freezeTime();

    opsLogin('ops@hirutasu.example.jp', 'password')->assertRedirect(url('/ops'));

    $this->assertAuthenticatedAs($operator, 'operator');
    $this->assertGuest('kitchen');
    expect($operator->refresh()->last_login_at?->equalTo(CarbonImmutable::now('UTC')))->toBeTrue();
});

it('メールは前後の空白と大小を見ない', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);

    opsLogin('  OPS@Hirutasu.Example.JP　', 'password')->assertRedirect(url('/ops'));

    $this->assertAuthenticatedAs($operator, 'operator');
});

it('ログインするとセッションの id が変わる。失敗では変わらない', function (): void {
    Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);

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
    ])->assertRedirect(url('/ops'));
    expect(session()->getId())->not->toBe($before);
});

it('remember を送っても「ログインしたまま」の cookie を出さず、remember_token も変えない', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    $rememberToken = $operator->remember_token;

    $response = opsLogin('ops@hirutasu.example.jp', 'password', ['remember' => 'on'])
        ->assertRedirect(url('/ops'));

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

it('メールとパスワードが空なら、それぞれの欄に出す', function (): void {
    opsLogin('', '')
        ->assertRedirect(route('public.ops.login'))
        ->assertSessionHasErrors([
            'email' => 'メールを入れてください。',
            'password' => 'パスワードを入れてください。',
        ]);
});

it('失敗の後の画面に、同じ文と前のメールが出る（パスワードは戻さない）', function (): void {
    Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);

    opsLogin('ops@hirutasu.example.jp', 'wrong-password');

    $this->get('/ops/login')
        ->assertOk()
        ->assertSee(LoginRequest::FAILED)
        ->assertSee('value="ops@hirutasu.example.jp"', false)
        ->assertDontSee('wrong-password');
});

it('同じメールと IP で 1 分に 5 回を超えると 429 で断る', function (): void {
    Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);

    for ($i = 0; $i < 5; $i++) {
        opsLogin('ops@hirutasu.example.jp', 'wrong-password')->assertRedirect(route('public.ops.login'));
    }

    // 6 回目は、正しいパスワードでも入れない
    opsLogin('ops@hirutasu.example.jp', 'password')->assertStatus(429);
    $this->assertGuest('operator');

    // 別のメールは数えが別
    Operator::factory()->create(['email' => 'other@hirutasu.example.jp']);
    opsLogin('other@hirutasu.example.jp', 'password')->assertRedirect(url('/ops'));
});

it('ログアウトすると運営者の組に入れず、セッションも作り直す', function (): void {
    Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);

    opsLogin('ops@hirutasu.example.jp', 'password')->assertRedirect(url('/ops'));
    $this->assertAuthenticated('operator');
    $before = session()->getId();

    $this->withCookie((string) config('session.cookie'), $before)
        ->post('/ops/logout', ['_token' => session()->token()])
        ->assertRedirect(route('public.ops.login'));

    $this->assertGuest('operator');
    expect(session()->getId())->not->toBe($before);

    // 次の要求でも入っていない（ログアウトの口は運営者の組にある）
    Auth::forgetGuards();
    $this->post('/ops/logout', ['_token' => session()->token()])->assertRedirect('/ops/login');
});

it('ログインしていない人のログアウトは、運営者のログインへ戻す', function (): void {
    $this->get('/ops/login')->assertOk();

    $this->post('/ops/logout', ['_token' => session()->token()])
        ->assertRedirect('/ops/login');
});
