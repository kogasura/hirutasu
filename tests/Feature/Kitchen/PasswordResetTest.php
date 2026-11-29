<?php

declare(strict_types=1);

use App\Mail\Kitchen\PasswordResetMail;
use App\Models\KitchenAccount;
use App\Support\StateWrites;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

// 店のオーナーのパスワードの再設定（設計書 §11-4 の 7・§13-2）。

/** リンクを使えないときの文（いつも同じ） */
const KITCHEN_RESET_REFUSED = 'このリンクは使えません。もう一度メールを送ってください';

beforeEach(function (): void {
    Mail::fake();
});

/**
 * 再設定のメールを頼む（画面を開いてから送る）。
 */
function kitchenResetForgot(TestCase $test, string $email): TestResponse
{
    $test->get('/kitchen/forgot')->assertOk();

    return $test->post('/kitchen/forgot', ['email' => $email]);
}

/**
 * 宛先に積まれた再設定のメールのリンクから、token と email を取り出す。
 *
 * @return array{url: string, token: string, email: string}
 */
function kitchenResetLinkTo(string $email): array
{
    $mails = Mail::queued(PasswordResetMail::class, fn (PasswordResetMail $mail): bool => $mail->hasTo($email))->values();
    expect($mails)->toHaveCount(1);

    /** @var PasswordResetMail $mail */
    $mail = $mails->first();
    parse_str((string) parse_url($mail->resetUrl, PHP_URL_QUERY), $query);

    $token = $query['token'] ?? null;
    $address = $query['email'] ?? null;
    assert(is_string($token) && is_string($address));

    return ['url' => $mail->resetUrl, 'token' => $token, 'email' => $address];
}

/**
 * リンクを開き、ボタンを押して確かめるところまで進める。
 *
 * @return TestResponse 確かめた POST の返事
 */
function kitchenResetCheck(TestCase $test, string $token, string $email): TestResponse
{
    $query = http_build_query(['token' => $token, 'email' => $email], '', '&', PHP_QUERY_RFC3986);
    $test->get('/kitchen/reset?'.$query)->assertOk();

    return $test->post('/kitchen/reset/check', ['token' => $token, 'email' => $email]);
}

it('再設定のメールを頼む画面を出す', function (): void {
    $this->get('/kitchen/forgot')
        ->assertOk()
        ->assertSee('パスワードの再設定')
        ->assertSee('name="email"', false);
});

it('返事はメールがあってもなくても同じ「メールを送りました」', function (string $email): void {
    KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);

    kitchenResetForgot($this, $email)
        ->assertRedirect(route('public.kitchen.forgot'))
        ->assertSessionHasNoErrors();

    $this->get('/kitchen/forgot')
        ->assertOk()
        ->assertSee('メールを送りました')
        ->assertSee('メールのリンクを開いてください');
})->with([
    'いる' => ['owner@hirutasu.example.jp'],
    'いない' => ['nobody@hirutasu.example.jp'],
]);

it('いるときだけ PasswordResetMail を積み、URL に token と email が入る', function (): void {
    KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);

    kitchenResetForgot($this, 'owner@hirutasu.example.jp');

    Mail::assertQueuedCount(1);
    Mail::assertNothingSent();

    $link = kitchenResetLinkTo('owner@hirutasu.example.jp');
    expect($link['url'])->toStartWith(url('/kitchen/reset').'?')
        ->and($link['token'])->not->toBe('')
        ->and($link['email'])->toBe('owner@hirutasu.example.jp');

    // token は password_reset_tokens にハッシュで入る
    $row = DB::table('password_reset_tokens')->sole();
    expect($row->email)->toBe('owner@hirutasu.example.jp')
        ->and($row->token)->not->toBe($link['token'])
        ->and(Hash::check($link['token'], (string) $row->token))->toBeTrue();
});

it('いないメールには何も積まず、token も作らない', function (): void {
    kitchenResetForgot($this, 'nobody@hirutasu.example.jp');

    Mail::assertNothingQueued();
    expect(DB::table('password_reset_tokens')->count())->toBe(0);
});

it('止めたアカウントと消したアカウントには、同じ返事でメールを積まない', function (Closure $disable): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    $disable($account);

    kitchenResetForgot($this, 'owner@hirutasu.example.jp')
        ->assertRedirect(route('public.kitchen.forgot'))
        ->assertSessionHas('kitchen_forgot_sent', true);

    Mail::assertNothingQueued();
    expect(DB::table('password_reset_tokens')->count())->toBe(0);
})->with([
    '止めた' => [fn (KitchenAccount $account) => StateWrites::run(fn () => $account->forceFill(['disabled_at' => now()])->save())],
    '消した' => [fn (KitchenAccount $account) => StateWrites::run(fn () => $account->delete())],
]);

it('形の違うメールは、形の誤りで戻す', function (string $email): void {
    kitchenResetForgot($this, $email)
        ->assertRedirect(route('public.kitchen.forgot'))
        ->assertSessionHasErrors('email');

    Mail::assertNothingQueued();
})->with([
    '空' => [''],
    '@ が無い' => ['owner.hirutasu.example.jp'],
    '全角の @' => ['owner＠hirutasu.example.jp'],
    '日本語のドメイン' => ['owner@昼タス.jp'],
]);

it('リンクを開いただけ（GET）では token を使わず、ボタンだけを出す', function (): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    kitchenResetForgot($this, 'owner@hirutasu.example.jp');
    $link = kitchenResetLinkTo('owner@hirutasu.example.jp');

    $this->get($link['url'])
        ->assertOk()
        ->assertSee('action="'.route('public.kitchen.reset.check').'"', false)
        ->assertSee('パスワードを決める')
        ->assertDontSee('name="password"', false);

    // 何度開いても token は残り、使える
    $this->get($link['url'])->assertOk();
    expect(DB::table('password_reset_tokens')->count())->toBe(1);

    $broker = Password::broker('kitchen_accounts');
    assert($broker instanceof PasswordBroker);
    expect($broker->tokenExists($account, $link['token']))->toBeTrue();
});

it('正しい token でパスワードを決め、ログインさせずに /kitchen/login へ戻し、新しいパスワードで入れる', function (): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    $rememberBefore = $account->remember_token;
    kitchenResetForgot($this, 'owner@hirutasu.example.jp');
    $link = kitchenResetLinkTo('owner@hirutasu.example.jp');

    kitchenResetCheck($this, $link['token'], $link['email'])->assertRedirect(route('public.kitchen.reset'));

    // パスワードの画面（session に生の token を置かない）
    $this->get('/kitchen/reset')
        ->assertOk()
        ->assertSee('action="'.route('public.kitchen.reset.store').'"', false)
        ->assertSee('name="password"', false);
    expect(json_encode(session()->all()))->not->toContain($link['token']);

    $this->post('/kitchen/reset', ['password' => 'new-password-123'])
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHas('kitchen_login_notice', 'パスワードを決めました');

    $this->assertGuest('kitchen');

    $account->refresh();
    expect(Hash::check('new-password-123', $account->password))->toBeTrue()
        ->and(Hash::check('password', $account->password))->toBeFalse()
        ->and($account->remember_token)->not->toBe($rememberBefore);

    // token は消える
    expect(DB::table('password_reset_tokens')->count())->toBe(0);

    // ログインの画面に知らせが出て、新しいパスワードで入れる
    $this->get('/kitchen/login')->assertOk()->assertSee('パスワードを決めました');
    Auth::forgetGuards();
    $this->post('/kitchen/login', ['email' => 'owner@hirutasu.example.jp', 'password' => 'new-password-123'])
        ->assertRedirect('/kitchen');
    $this->assertAuthenticatedAs($account, 'kitchen');
});

it('短いパスワードはパスワードの画面へ戻し、token は使わない', function (): void {
    KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    kitchenResetForgot($this, 'owner@hirutasu.example.jp');
    $link = kitchenResetLinkTo('owner@hirutasu.example.jp');
    kitchenResetCheck($this, $link['token'], $link['email']);
    $this->get('/kitchen/reset')->assertOk();

    $this->post('/kitchen/reset', ['password' => 'short'])
        ->assertRedirect(route('public.kitchen.reset'))
        ->assertSessionHasErrors(['password' => '短すぎます。8 文字以上にしてください'])
        ->assertSessionMissing('_old_input.password');

    expect(DB::table('password_reset_tokens')->count())->toBe(1);

    // 戻った画面はパスワードの画面のまま、誤りの文を出す（テストの側で session を読むと次の要求の flash が崩れるので、別に送って追う）
    $this->followingRedirects()
        ->post('/kitchen/reset', ['password' => 'short'])
        ->assertOk()
        ->assertSee('name="password"', false)
        ->assertSee('＊短すぎます。8 文字以上にしてください');
});

it('期限切れ・でたらめ・メール違いの token は、同じ文で断る', function (string $case): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    $passwordBefore = $account->password;
    kitchenResetForgot($this, 'owner@hirutasu.example.jp');
    $link = kitchenResetLinkTo('owner@hirutasu.example.jp');

    [$token, $email] = match ($case) {
        'expired' => [$link['token'], $link['email']],
        'random' => [str_repeat('a', 64), $link['email']],
        'other' => [$link['token'], 'nobody@hirutasu.example.jp'],
    };

    if ($case === 'expired') {
        // 期限は 60 分（config/auth.php）
        $this->travel(61)->minutes();
    }

    kitchenResetCheck($this, $token, $email)
        ->assertRedirect(route('public.kitchen.forgot'))
        ->assertSessionHas('kitchen_reset_refused', KITCHEN_RESET_REFUSED);

    $this->get('/kitchen/forgot')->assertOk()->assertSee(KITCHEN_RESET_REFUSED);

    // 確かめていないので、パスワードの画面は開けない・決められない
    $this->get('/kitchen/reset')->assertRedirect(route('public.kitchen.forgot'));
    $this->post('/kitchen/reset', ['password' => 'new-password-123'])
        ->assertRedirect(route('public.kitchen.forgot'))
        ->assertSessionHas('kitchen_reset_refused', KITCHEN_RESET_REFUSED);

    expect($account->refresh()->password)->toBe($passwordBefore);
})->with(['期限切れ' => ['expired'], 'でたらめ' => ['random'], 'メール違い' => ['other']]);

it('一度使った token は、もう確かめられない', function (): void {
    KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    kitchenResetForgot($this, 'owner@hirutasu.example.jp');
    $link = kitchenResetLinkTo('owner@hirutasu.example.jp');

    kitchenResetCheck($this, $link['token'], $link['email']);
    $this->post('/kitchen/reset', ['password' => 'new-password-123'])->assertRedirect(route('public.kitchen.login'));

    kitchenResetCheck($this, $link['token'], $link['email'])
        ->assertRedirect(route('public.kitchen.forgot'))
        ->assertSessionHas('kitchen_reset_refused', KITCHEN_RESET_REFUSED);

    // 決めた後は session の確かめも消えている
    $this->post('/kitchen/reset', ['password' => 'other-password-456'])
        ->assertRedirect(route('public.kitchen.forgot'));
});

it('確かめた後に止めたアカウントは、パスワードを決められない', function (): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    $passwordBefore = $account->password;
    kitchenResetForgot($this, 'owner@hirutasu.example.jp');
    $link = kitchenResetLinkTo('owner@hirutasu.example.jp');
    kitchenResetCheck($this, $link['token'], $link['email'])->assertRedirect(route('public.kitchen.reset'));

    StateWrites::run(fn () => $account->forceFill(['disabled_at' => now()])->save());

    $this->post('/kitchen/reset', ['password' => 'new-password-123'])
        ->assertRedirect(route('public.kitchen.forgot'))
        ->assertSessionHas('kitchen_reset_refused', KITCHEN_RESET_REFUSED);

    expect($account->refresh()->password)->toBe($passwordBefore);
});

it('止めたアカウントは、token があっても確かめられない', function (): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    kitchenResetForgot($this, 'owner@hirutasu.example.jp');
    $link = kitchenResetLinkTo('owner@hirutasu.example.jp');

    StateWrites::run(fn () => $account->forceFill(['disabled_at' => now()])->save());

    kitchenResetCheck($this, $link['token'], $link['email'])
        ->assertRedirect(route('public.kitchen.forgot'))
        ->assertSessionHas('kitchen_reset_refused', KITCHEN_RESET_REFUSED);
});

it('リンクの無い GET と、形の違う確かめは、同じ文で断る', function (): void {
    $this->get('/kitchen/reset')->assertRedirect(route('public.kitchen.forgot'))
        ->assertSessionHas('kitchen_reset_refused', KITCHEN_RESET_REFUSED);
    $this->get('/kitchen/reset?token=abc')->assertRedirect(route('public.kitchen.forgot'));

    $this->post('/kitchen/reset/check', ['token' => '', 'email' => ''])
        ->assertRedirect(route('public.kitchen.forgot'))
        ->assertSessionHas('kitchen_reset_refused', KITCHEN_RESET_REFUSED);
    $this->post('/kitchen/reset/check', ['token' => ['x'], 'email' => 'owner@hirutasu.example.jp'])
        ->assertRedirect(route('public.kitchen.forgot'));
});

it('同じメールに続けて頼んでも、60 秒の内は 2 通目を積まない（返事は同じ）', function (): void {
    KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);

    kitchenResetForgot($this, 'owner@hirutasu.example.jp')->assertSessionHas('kitchen_forgot_sent', true);
    kitchenResetForgot($this, 'owner@hirutasu.example.jp')->assertSessionHas('kitchen_forgot_sent', true);

    Mail::assertQueuedCount(1);
});

it('再設定のメールの POST は、メールごとの上限を超えると 429', function (): void {
    config(['hirutasu.rate_limits.password_email' => 2]);

    $this->post('/kitchen/forgot', ['email' => 'owner@hirutasu.example.jp'])->assertRedirect();
    $this->post('/kitchen/forgot', ['email' => 'OWNER@hirutasu.example.jp'])->assertRedirect();
    $this->post('/kitchen/forgot', ['email' => 'owner@hirutasu.example.jp'])->assertStatus(429);

    // 別のメールは別に数える
    $this->post('/kitchen/forgot', ['email' => 'other@hirutasu.example.jp'])->assertRedirect();
});

it('再設定のメールの POST は、IP ごとの上限を超えると 429', function (): void {
    config(['hirutasu.rate_limits.password_ip' => 2]);

    $this->post('/kitchen/forgot', ['email' => 'a@hirutasu.example.jp'])->assertRedirect();
    $this->post('/kitchen/forgot', ['email' => 'b@hirutasu.example.jp'])->assertRedirect();
    $this->post('/kitchen/forgot', ['email' => 'c@hirutasu.example.jp'])->assertStatus(429);
});
