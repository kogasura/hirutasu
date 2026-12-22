<?php

declare(strict_types=1);

use App\Auth\DeviceCookie;
use App\Auth\LoginGuard;
use App\Mail\Ops\PasswordResetMail;
use App\Models\Operator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Tests\Support\TrustedDeviceCookie;

uses(RefreshDatabase::class);

// 運営者を止めた・パスワードを決め直したときに、前からのセッションを切る（設計書 §11-5・App\Auth\OperatorLoginVersion）。

/** 運営者のログインのメール */
const OST_EMAIL = 'ops@example.test';

/**
 * ログインの画面から、パスワードで入る（信じた端末の cookie を付けて、確認コードを飛ばす）。
 *
 * @param  array<string, string>|null  $device  端末の cookie。無ければ新しく作る
 */
function ostLogin(Operator $operator, string $password = 'password', ?array $device = null): void
{
    Auth::forgetGuards();
    test()->withCookies($device ?? TrustedDeviceCookie::for($operator));
    test()->get('/ops/login')->assertOk();
    test()->post('/ops/login', ['email' => OST_EMAIL, 'password' => $password])->assertRedirect(route('ops.sites.index'));
    Auth::forgetGuards();
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create(['email' => OST_EMAIL]);
});

it('パスワードを決め直すと、前のセッションはログインの画面へ。決め直した本人は新しいパスワードで入れる', function (): void {
    Mail::fake();
    ostLogin($this->operator);
    $this->get('/ops/operators')->assertOk();
    $before = session()->all();

    // 別のブラウザで、メールのリンクから決め直す
    session()->flush();
    Auth::forgetGuards();
    $this->get('/ops/forgot')->assertOk();
    $this->post('/ops/forgot', ['email' => OST_EMAIL])->assertRedirect();
    $mail = Mail::queued(PasswordResetMail::class)->sole();
    $reset = opsLinkPost('/ops/reset', opsLinkFromUrl($mail->resetUrl), ['password' => 'new-password-1'])
        ->assertRedirect(route('public.ops.login'));

    // 前のセッションの要求は、モデルを引く前に切る（無い id でも 404 にならない）
    session()->flush();
    session()->put($before);
    Auth::forgetGuards();
    $this->get('/ops/operators/999999')->assertRedirect('/ops/login');
    $this->assertGuest('operator');

    $name = DeviceCookie::name(LoginGuard::Operator);
    ostLogin($this->operator, 'new-password-1', [$name => (string) $reset->getCookie($name)?->getValue()]);
    $this->get('/ops/operators')->assertOk();
});

it('止めて戻した後も、前のセッションは使えない。止めた側のセッションは切れない', function (): void {
    ostLogin($this->operator);
    $this->get('/ops/operators')->assertOk();
    $before = session()->all();

    // 別の運営者が、止めて戻す（その間、止められた人の要求は無い）
    session()->flush();
    $other = Operator::factory()->create();
    $this->actingAs($other, 'operator');
    $this->post("/ops/operators/{$this->operator->id}/disable")->assertSessionHas('notice.text', '停止しました');
    $this->post("/ops/operators/{$this->operator->id}/enable")->assertSessionHas('notice.text', '再開しました');
    $this->get('/ops/operators')->assertOk();

    session()->flush();
    session()->put($before);
    Auth::forgetGuards();
    $this->get('/ops/operators')->assertRedirect('/ops/login');
    $this->assertGuest('operator');
});
