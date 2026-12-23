<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Testing\TestResponse;
use Tests\Support\TrustedDeviceCookie;
use Tests\TestCase;

uses(RefreshDatabase::class);

// 店のオーナーのログインとログアウト（設計書 §11-4 の 9・§13-2）。
// 入れることを見るテストは、信じた端末の cookie を付けて送る（新しい端末の確認コードは LoginCodeTest・D-105）。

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

it('見出しと題は「お店のログイン」で、運営者のログインへのリンクを出さない', function (): void {
    $dom = HTMLDocument::createFromString((string) $this->get('/kitchen/login')->assertOk()->getContent(), LIBXML_NOERROR);
    $opsLinks = array_filter(
        iterator_to_array($dom->querySelectorAll('a[href]')),
        fn (Element $link): bool => str_contains((string) $link->getAttribute('href'), '/ops'),
    );

    expect(trim((string) $dom->querySelector('h1')?->textContent))->toBe('お店のログイン')
        ->and(trim((string) $dom->querySelector('title')?->textContent))->toBe('お店のログイン｜ひるたす')
        ->and($opsLinks)->toBe([]);
});

it('正しいメールとパスワードで入り、/kitchen へ行き、last_login_at を書く', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 01:23:45.678901', 'UTC'));
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    $this->withCookies(TrustedDeviceCookie::for($account));

    kitchenLoginPost($this, ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'])
        ->assertRedirect('/kitchen')
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($account, 'kitchen');
    expect($account->refresh()->last_login_at?->format('Y-m-d H:i:s.u'))->toBe('2026-11-30 01:23:45.678901');
});

it('ログインしたらセッションの id を作り直す', function (): void {
    $this->withCookies(TrustedDeviceCookie::for(KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp'])));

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

it('DB の照合が同じと見る別の字のメールは、正しいパスワードでも同じ文で入れない', function (): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@example.test']);
    $this->withCookies(TrustedDeviceCookie::for($account));

    // 途中に見えない字（U+200B）
    kitchenLoginPost($this, ['email' => "ow\u{200B}ner@example.test", 'password' => 'password'])
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => KITCHEN_LOGIN_FAILED]);

    $this->assertGuest('kitchen');
});

it('止めたアカウントは、正しいパスワードでも同じ文で入れない', function (): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    kitchenDisable($account);

    kitchenLoginPost($this, ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'])
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => KITCHEN_LOGIN_FAILED]);

    $this->assertGuest('kitchen');
    expect($account->refresh()->last_login_at)->toBeNull();
});

it('ログアウトすると、ログインを外し、セッションを捨てて /kitchen/login へ行く', function (): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    $this->withCookies(TrustedDeviceCookie::for($account));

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

it('「ログインしたまま」の切り替えを出さず、入ると 1 年の「ログインしたまま」の cookie を出す', function (): void {
    $this->freezeTime();
    $this->withCookies(TrustedDeviceCookie::for(KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp'])));

    $this->get('/kitchen/login')->assertOk()->assertDontSee('name="remember"', false);
    $cookie = $this->post('/kitchen/login', ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'])
        ->assertRedirect('/kitchen')
        ->getCookie(Auth::guard('kitchen')->getRecallerName(), false);

    expect($cookie)->not->toBeNull()
        ->and($cookie?->getExpiresTime())->toBe(now()->addDays(365)->getTimestamp());
});

it('セッションが切れても cookie で入り直せ、同じ中身の cookie を新しい 1 年で出し直す。remember_token は変えない', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'));
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    $this->withCookies(TrustedDeviceCookie::for($account));
    $name = Auth::guard('kitchen')->getRecallerName();

    $value = (string) kitchenLoginPost($this, ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'])
        ->assertRedirect('/kitchen')
        ->getCookie($name)?->getValue();
    expect($value)->not->toBe('');
    $token = $account->refresh()->remember_token;

    // 200 日後、セッションを捨てて cookie だけで開く（テストでは cookie の積み置きが要求をまたいで残るので、先に空ける）
    $this->travelTo(CarbonImmutable::parse('2027-06-19 00:00:00', 'UTC'));
    session()->flush();
    Auth::forgetGuards();
    Cookie::flushQueuedCookies();
    $refreshed = $this->withCookie($name, $value)->get('/kitchen')->assertOk()->getCookie($name);

    $this->assertAuthenticatedAs($account, 'kitchen');
    expect($refreshed?->getValue())->toBe($value)
        ->and($refreshed?->getExpiresTime())->toBe(now()->addDays(365)->getTimestamp())
        ->and($account->refresh()->remember_token)->toBe($token);

    // セッションで入れる間は出し直さない（テストでは cookie の積み置きが要求をまたいで残るので、先に空ける）
    Auth::forgetGuards();
    Cookie::flushQueuedCookies();
    $this->get('/kitchen')->assertOk()->assertCookieMissing($name);
});

it('別のアカウントの cookie が残るブラウザで、セッションが切れた後に入ると、cookie は入った人の物になる', function (): void {
    $a = KitchenAccount::factory()->create(['email' => 'a@hirutasu.example.jp']);
    $b = KitchenAccount::factory()->create(['email' => 'b@hirutasu.example.jp']);
    $name = Auth::guard('kitchen')->getRecallerName();

    $valueA = (string) kitchenLoginPost($this->withCookies(TrustedDeviceCookie::for($a)), ['email' => 'a@hirutasu.example.jp', 'password' => 'password'])
        ->getCookie($name)?->getValue();
    expect($valueA)->not->toBe('');
    $this->withCookies(TrustedDeviceCookie::for($b));

    // A の cookie を付けたまま、セッションの無い状態で B として入る（レート制限が先に A の cookie で入り直す）
    session()->flush();
    Auth::forgetGuards();
    Cookie::flushQueuedCookies();
    $valueB = (string) $this->withCookie($name, $valueA)
        ->post('/kitchen/login', ['email' => 'b@hirutasu.example.jp', 'password' => 'password'])
        ->assertRedirect('/kitchen')
        ->getCookie($name)?->getValue();

    expect(explode('|', $valueB)[0])->toBe((string) $b->id);

    session()->flush();
    Auth::forgetGuards();
    Cookie::flushQueuedCookies();
    $this->withCookie($name, $valueB)->get('/kitchen')->assertOk();
    $this->assertAuthenticatedAs($b, 'kitchen');
});

it('ログアウトすると「ログインしたまま」の cookie を消し、その cookie では入り直せない', function (): void {
    $this->withCookies(TrustedDeviceCookie::for(KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp'])));
    $name = Auth::guard('kitchen')->getRecallerName();

    $value = (string) kitchenLoginPost($this, ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'])
        ->getCookie($name)?->getValue();
    expect($value)->not->toBe('');

    Auth::forgetGuards();
    $forgotten = $this->withCookie($name, $value)->post('/kitchen/logout')
        ->assertRedirect(route('public.kitchen.login'))
        ->getCookie($name, false);
    expect($forgotten)->not->toBeNull()
        ->and($forgotten?->getExpiresTime())->toBeLessThan(now()->getTimestamp());

    session()->flush();
    Auth::forgetGuards();
    $this->withCookie($name, $value)->get('/kitchen')->assertRedirect('/kitchen/login');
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
