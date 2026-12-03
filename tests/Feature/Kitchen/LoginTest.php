<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

// 店のオーナーのログインとログアウト（設計書 §11-4 の 9・§13-2）。

/** 入れないときの文（いつも同じ） */
const KITCHEN_LOGIN_FAILED = 'メールかパスワードが違います';

/**
 * ログインの画面を開いてから送る（戻る先の流れを本物に寄せる）。
 *
 * @param  array<string, string>  $input
 */
function kitchenLoginPost(TestCase $test, array $input): TestResponse
{
    $test->get('/kitchen/login')->assertOk();

    return $test->post('/kitchen/login', $input);
}

/**
 * セッションの cookie を付けて次の要求を送る形にする（テストの要求は cookie を持ち越さないので、id を名指しで渡す）。
 */
function kitchenLoginWithSession(TestCase $test, string $id): TestCase
{
    $name = config('session.cookie');
    assert(is_string($name));

    return $test->withCookie($name, $id);
}

it('ログインの画面を出す', function (): void {
    $this->get('/kitchen/login')
        ->assertOk()
        ->assertSee('昼タス')
        ->assertSee('name="email"', false)
        ->assertSee('name="password"', false)
        ->assertSee('name="remember"', false)
        ->assertSee('ログインしたまま')
        ->assertSee('href="'.route('public.kitchen.forgot').'"', false);
});

it('正しいメールとパスワードで入り、/kitchen へ行き、last_login_at を書く', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 01:23:45.678901', 'UTC'));
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);

    kitchenLoginPost($this, ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'])
        ->assertRedirect('/kitchen')
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($account, 'kitchen');
    expect($account->refresh()->last_login_at?->format('Y-m-d H:i:s.u'))->toBe('2026-11-30 01:23:45.678901');
});

it('メールの前後の空白を落としてから引く', function (): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);

    kitchenLoginPost($this, ['email' => "　owner@hirutasu.example.jp\t", 'password' => 'password'])
        ->assertRedirect('/kitchen');

    $this->assertAuthenticatedAs($account, 'kitchen');
});

it('ログインしたらセッションの id を作り直す', function (): void {
    KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);

    $this->get('/kitchen/login')->assertOk();
    $before = session()->getId();

    // 入れないときは同じ id のまま（cookie の id が使われていることを先に確かめる）
    kitchenLoginWithSession($this, $before)
        ->post('/kitchen/login', ['email' => 'owner@hirutasu.example.jp', 'password' => 'wrong'])
        ->assertRedirect(route('public.kitchen.login'));
    expect(session()->getId())->toBe($before);

    kitchenLoginWithSession($this, $before)
        ->post('/kitchen/login', ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'])
        ->assertRedirect('/kitchen');

    expect(session()->getId())->not->toBe($before);
});

it('入れないときは、メールがあってもなくても同じ文で戻し、パスワードを残さない', function (string $email, string $password): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);

    kitchenLoginPost($this, ['email' => $email, 'password' => $password])
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => KITCHEN_LOGIN_FAILED])
        ->assertSessionHasInput('email', $email)
        ->assertSessionMissing('_old_input.password');

    $this->assertGuest('kitchen');
    expect($account->refresh()->last_login_at)->toBeNull();

    // 戻った画面に同じ文が出て、メールは残る（テストの側で session を読むと次の要求の flash が崩れるので、別に送って追う）
    $this->followingRedirects()
        ->post('/kitchen/login', ['email' => $email, 'password' => $password])
        ->assertOk()
        ->assertSee('＊'.KITCHEN_LOGIN_FAILED)
        ->assertSee('value="'.$email.'"', false);
})->with([
    'パスワードが違う' => ['owner@hirutasu.example.jp', 'wrong-password'],
    'メールが無い' => ['nobody@hirutasu.example.jp', 'password'],
]);

it('空の入力は、欄ごとに入れてくださいと出す', function (): void {
    kitchenLoginPost($this, ['email' => '', 'password' => ''])
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => 'メールを入れてください', 'password' => 'パスワードを入れてください']);

    $this->assertGuest('kitchen');
});

it('止めたアカウントと消したアカウントは、正しいパスワードでも同じ文で入れない', function (Closure $disable): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    $disable($account);

    kitchenLoginPost($this, ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'])
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => KITCHEN_LOGIN_FAILED]);

    $this->assertGuest('kitchen');
    expect(KitchenAccount::withTrashed()->findOrFail($account->id)->last_login_at)->toBeNull();
})->with([
    '止めた' => [fn (KitchenAccount $account) => kitchenDisable($account)],
    '消した' => [fn (KitchenAccount $account) => StateWrites::run(fn () => $account->delete())],
]);

it('「ログインしたまま」を選ぶと remember の cookie を付け、選ばなければ付けない', function (bool $remember): void {
    KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    $recaller = Auth::guard('kitchen')->getRecallerName();

    $input = ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'];

    if ($remember) {
        $input['remember'] = '1';
    }

    $response = kitchenLoginPost($this, $input)->assertRedirect('/kitchen');

    if ($remember) {
        $response->assertCookie($recaller);
        // 期限は kitchen の guard の 30 日（config/auth.php）
        $cookie = collect($response->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === $recaller);
        expect($cookie?->getExpiresTime())->toBeGreaterThan(now()->addDays(29)->getTimestamp())
            ->and($cookie?->getExpiresTime())->toBeLessThanOrEqual(now()->addDays(30)->getTimestamp() + 5);
    } else {
        $response->assertCookieMissing($recaller);
    }
})->with(['選ぶ' => [true], '選ばない' => [false]]);

it('ログインしたまま /kitchen/login を開くと /kitchen へ行く', function (): void {
    $account = KitchenAccount::factory()->create();

    $this->actingAs($account, 'kitchen')
        ->get('/kitchen/login')
        ->assertRedirect('/kitchen');
});

it('ログアウトすると、ログインを外し、セッションを捨てて /kitchen/login へ行く', function (): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);

    kitchenLoginPost($this, ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'])->assertRedirect('/kitchen');
    $this->assertAuthenticatedAs($account, 'kitchen');
    session()->put('left', 'x');
    $before = session()->getId();
    $tokenBefore = session()->token();

    kitchenLoginWithSession($this, $before)->post('/kitchen/logout')->assertRedirect(route('public.kitchen.login'));

    $this->assertGuest('kitchen');
    expect(session()->getId())->not->toBe($before)
        ->and(session()->token())->not->toBe($tokenBefore)
        ->and(session()->has('left'))->toBeFalse();
});

it('ログアウトした後のログインの画面に「ログアウトしました」を出す（1 回だけ）', function (): void {
    $account = KitchenAccount::factory()->create();

    $this->actingAs($account, 'kitchen')->post('/kitchen/logout')
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHas('kitchen_login_notice', 'ログアウトしました');

    $this->get('/kitchen/login')->assertOk()
        ->assertSee('<span class="grow">ログアウトしました</span>', false);

    // 知らせは flash なので、開き直すと消える
    $this->get('/kitchen/login')->assertOk()->assertDontSee('ログアウトしました');
});

it('ログインしていなければ、ログアウトはログインの画面へ戻すだけ', function (): void {
    $this->post('/kitchen/logout')->assertRedirect('/kitchen/login');

    $this->assertGuest('kitchen');
});

it('ログインの POST は、同じメールと IP で上限を超えると 429', function (): void {
    config(['hirutasu.rate_limits.login' => 2]);
    KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);

    $this->post('/kitchen/login', ['email' => 'owner@hirutasu.example.jp', 'password' => 'wrong'])->assertRedirect();
    $this->post('/kitchen/login', ['email' => 'owner@hirutasu.example.jp', 'password' => 'wrong'])->assertRedirect();
    // 上限を超えたら、正しいパスワードでも入れない
    $this->post('/kitchen/login', ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'])->assertStatus(429);

    $this->assertGuest('kitchen');

    // 別のメールは別に数える
    $this->post('/kitchen/login', ['email' => 'other@hirutasu.example.jp', 'password' => 'wrong'])->assertRedirect();
});
