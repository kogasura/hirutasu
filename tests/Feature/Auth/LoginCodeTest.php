<?php

declare(strict_types=1);

use App\Auth\DeviceCookie;
use App\Auth\LoginGuard;
use App\Mail\AlertMail;
use App\Mail\LoginCodeMail;
use App\Models\AuditLog;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Models\TrustedDevice;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\TrustedDeviceCookie;
use Tests\TestCase;

uses(RefreshDatabase::class);

// 新しい端末で入るときだけ、メールの確認コードを聞く（D-105・設計書 §11-4 の 12・§11-5 の 8）。
// メールのリンクの後に信じる・止める・決め直しで消すは TrustedDeviceTest。

/** 店のオーナーのメール */
const LC_KITCHEN_EMAIL = 'owner@hirutasu.example.jp';

/** 運営者のメール */
const LC_OPS_EMAIL = 'ops@hirutasu.example.jp';

/** 上限の字（ログインの画面にもコードの画面にも同じ字） */
const LC_LIMITED = '時間をおいてから、もう一度ためしてください。急ぐときは「パスワードを忘れた」から決め直してください';

/** guard ごとの、アカウントを作る閉包 */
dataset('login code guards', [
    'お店' => [LoginGuard::Kitchen, fn (): KitchenAccount => KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL])],
    '運営' => [LoginGuard::Operator, fn (): Operator => Operator::factory()->create(['email' => LC_OPS_EMAIL])],
]);

/** guard のログインの道（/kitchen/login・/ops/login） */
function lcLoginPath(LoginGuard $guard): string
{
    return $guard === LoginGuard::Kitchen ? '/kitchen/login' : '/ops/login';
}

/**
 * ログインの画面を開いてから、パスワードを送る。
 */
function lcLogin(TestCase $test, LoginGuard $guard, string $email, string $password = 'password'): TestResponse
{
    Auth::forgetGuards();
    $test->get(lcLoginPath($guard))->assertOk();

    return $test->post(lcLoginPath($guard), ['email' => $email, 'password' => $password]);
}

/** コードを送る */
function lcCode(TestCase $test, LoginGuard $guard, string $code): TestResponse
{
    return $test->post(lcLoginPath($guard).'/code', ['code' => $code]);
}

/**
 * 宛先に送った確認コードのメール（送った順）。
 *
 * @return list<LoginCodeMail>
 */
function lcMails(string $email): array
{
    /** @var list<LoginCodeMail> */
    return Mail::sent(LoginCodeMail::class, fn (LoginCodeMail $mail): bool => $mail->hasTo($email))->values()->all();
}

/** 宛先に送った確認コード（1 通目） */
function lcSentCode(string $email): string
{
    $mails = lcMails($email);
    expect($mails)->not->toBeEmpty();

    return $mails[0]->code;
}

/** 1 つ違うコード（送ったコードと必ず違う 6 桁） */
function lcWrong(string $code): string
{
    return str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT);
}

beforeEach(function (): void {
    Mail::fake();
});

it('新しい端末では、パスワードが合ってもコードの画面へ進み、メールのコードで入ると、その端末を信じる（:dataset）', function (LoginGuard $guard, Closure $make): void {
    $this->freezeTime();
    $account = $make();

    lcLogin($this, $guard, $account->email)->assertRedirect(route($guard->codeRoute()));
    $this->assertGuest($guard->value);

    // ログインのメールに 1 通。本文に 6 桁
    expect(lcMails($account->email))->toHaveCount(1);
    Mail::assertSentCount(1);
    $code = lcSentCode($account->email);
    expect($code)->toMatch('/\A\d{6}\z/');

    // コードの画面は数字の欄で、メールアドレスを出さない
    $this->get(route($guard->codeRoute()))->assertOk()
        ->assertSee('inputmode="numeric"', false)
        ->assertSee('autocomplete="one-time-code"', false)
        ->assertDontSee($account->email);

    // 全角で打っても入れる
    $response = lcCode($this, $guard, mb_convert_kana($code, 'N'))->assertRedirect(route($guard->homeRoute()));
    $this->assertAuthenticatedAs($account, $guard->value);

    $device = TrustedDevice::query()->sole();
    $cookie = $response->getCookie(DeviceCookie::name($guard));
    expect($device->getAttribute($guard->deviceColumn()))->toBe($account->id)
        ->and($cookie)->not->toBeNull()
        ->and(app(Tokens::class)->hash((string) $cookie?->getValue()))->toBe($device->token_hash)
        ->and($cookie?->isHttpOnly())->toBeTrue()
        ->and($cookie?->getExpiresTime())->toBe(now()->addDays(365)->getTimestamp());

    $audit = AuditLog::query()->sole();
    expect($audit->action)->toBe($guard->auditTarget().'.device_trusted')
        ->and($audit->actor_type)->toBe($guard->actorType())
        ->and($audit->actor_id)->toBe($account->id)
        ->and($audit->target_id)->toBe((string) $account->id)
        ->and($audit->metadata)->toBe(['detail' => ['via' => 'code']]);

    // 「ログインしたまま」はお店だけ
    $remember = $response->getCookie(Auth::guard($guard->value)->getRecallerName(), false);
    expect($remember !== null)->toBe($guard->remember());
})->with('login code guards');

it('信じた端末の cookie があれば、コードなしで入る。前に使ってから 1 日より後なら、端末の期限を延ばす（:dataset）', function (LoginGuard $guard, Closure $make): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'));
    $account = $make();
    $this->withCookies(TrustedDeviceCookie::for($account));

    $this->travelTo(CarbonImmutable::parse('2026-12-03 00:00:00', 'UTC'));
    $response = lcLogin($this, $guard, $account->email)->assertRedirect(route($guard->homeRoute()));

    $this->assertAuthenticatedAs($account, $guard->value);
    Mail::assertNothingSent();
    expect(TrustedDevice::query()->sole()->last_used_at->equalTo(CarbonImmutable::now('UTC')))->toBeTrue()
        ->and($response->getCookie(DeviceCookie::name($guard))?->getExpiresTime())->toBe(now()->addDays(365)->getTimestamp());

    // 同じ日の次のログインでは書かない（cookie も出し直さない）
    Auth::guard($guard->value)->logout();
    $this->travel(1)->hours();
    lcLogin($this, $guard, $account->email)->assertRedirect(route($guard->homeRoute()))->assertCookieMissing(DeviceCookie::name($guard));
    expect(TrustedDevice::query()->sole()->last_used_at->format('Y-m-d H'))->toBe('2026-12-03 00');
})->with('login code guards');

it('パスワードが違うときは、コードの画面へ進まず、メールも送らず、今と同じ文を出す', function (): void {
    KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);

    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL, 'wrong-password')
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => 'メールかパスワードが違います']);

    Mail::assertNothingSent();
    $this->get('/kitchen/login/code')->assertRedirect(route('public.kitchen.login'));
});

it('コードの待ちがあっても、別の字のメールを送ると、待ちを捨ててログインの画面に断りを出す', function (): void {
    KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);
    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL)->assertRedirect(route('public.kitchen.login.code'));

    $this->followingRedirects()
        ->post('/kitchen/login', ['email' => 'ōwner@hirutasu.example.jp', 'password' => 'password'])
        ->assertOk()
        ->assertSee('＊メールかパスワードが違います');
});

it('待ちが無いと、コードの画面も、コードの POST も、ログインの画面へ戻し、入れない', function (): void {
    KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);

    $this->get('/kitchen/login/code')->assertRedirect(route('public.kitchen.login'));
    $this->post('/kitchen/login/code', ['code' => '123456'])
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => 'コードの期限が切れました。もう一度ログインしてください']);
    $this->post('/ops/login/code', ['code' => '123456'])->assertRedirect(route('public.ops.login'));

    $this->assertGuest('kitchen');
    $this->assertGuest('operator');
});

it('違うコードを 5 回送ると待ちを消し、その後は正しいコードでも入れない', function (): void {
    KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);
    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL)->assertRedirect(route('public.kitchen.login.code'));
    $code = lcSentCode(LC_KITCHEN_EMAIL);

    for ($i = 0; $i < 4; $i++) {
        lcCode($this, LoginGuard::Kitchen, lcWrong($code))
            ->assertRedirect(route('public.kitchen.login.code'))
            ->assertSessionHasErrors(['code' => 'コードが違います']);
    }

    lcCode($this, LoginGuard::Kitchen, lcWrong($code))
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => 'もう一度ログインしてください']);
    lcCode($this, LoginGuard::Kitchen, $code)->assertRedirect(route('public.kitchen.login'));

    $this->assertGuest('kitchen');
    expect(TrustedDevice::query()->count())->toBe(0);
});

it('1 日のまちがいが上限に届くと、ほかの待ちの正しいコードでも、ログインし直しても断り、アラートは 1 回。決め直すと数えが消える', function (): void {
    config(['hirutasu.login_code.fails_per_day' => 3, 'hirutasu.alert_email' => 'alert@hirutasu.example.jp']);
    $account = KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);

    // 端末 1 の待ち（コードは届いたまま）
    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL)->assertRedirect(route('public.kitchen.login.code'));
    $first = lcSentCode(LC_KITCHEN_EMAIL);
    $sessionOne = session()->all();

    // 端末 2 で上限までまちがえる
    session()->flush();
    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL)->assertRedirect(route('public.kitchen.login.code'));
    $second = lcMails(LC_KITCHEN_EMAIL)[1]->code;
    lcCode($this, LoginGuard::Kitchen, lcWrong($second))->assertRedirect(route('public.kitchen.login.code'));
    lcCode($this, LoginGuard::Kitchen, lcWrong($second))->assertRedirect(route('public.kitchen.login.code'));
    lcCode($this, LoginGuard::Kitchen, lcWrong($second))
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => LC_LIMITED]);

    // 端末 1 の正しいコードも比べずに断る
    session()->flush();
    session()->put($sessionOne);
    lcCode($this, LoginGuard::Kitchen, $first)
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => LC_LIMITED]);
    $this->assertGuest('kitchen');

    // ログインし直しても、メールを送らない
    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL)
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => LC_LIMITED]);
    expect(lcMails(LC_KITCHEN_EMAIL))->toHaveCount(2);
    Mail::assertQueued(AlertMail::class, 1);
    Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => str_contains($mail->alertSubject, '店のアカウント '.$account->id)
        && ! str_contains($mail->alertSubject.$mail->alertBody, LC_KITCHEN_EMAIL));

    // パスワードを決め直すと数えが消え、新しい端末にはまたコードを送る
    session()->flush();
    $token = Password::broker('kitchen_accounts')->createToken($account);
    $this->post('/kitchen/reset/check', ['token' => $token, 'email' => LC_KITCHEN_EMAIL])->assertRedirect(route('public.kitchen.reset'));
    $this->post('/kitchen/reset', ['password' => 'new-password-123'])->assertRedirect(route('public.kitchen.login'));
    session()->flush();
    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL, 'new-password-123')->assertRedirect(route('public.kitchen.login.code'));
    expect(lcMails(LC_KITCHEN_EMAIL))->toHaveCount(3);
});

it('コードの POST は、待ちのアカウントごとに 1 分の上限を超えると 429', function (): void {
    config(['hirutasu.rate_limits.login_code' => 2]);
    KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);
    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL)->assertRedirect(route('public.kitchen.login.code'));
    $code = lcSentCode(LC_KITCHEN_EMAIL);

    lcCode($this, LoginGuard::Kitchen, lcWrong($code))->assertRedirect(route('public.kitchen.login.code'));
    lcCode($this, LoginGuard::Kitchen, lcWrong($code))->assertRedirect(route('public.kitchen.login.code'));
    lcCode($this, LoginGuard::Kitchen, $code)->assertStatus(429);

    $this->assertGuest('kitchen');
});

it('30 分を過ぎたコードでは入れず、コードの画面も開けない', function (): void {
    KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);
    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL)->assertRedirect(route('public.kitchen.login.code'));
    $code = lcSentCode(LC_KITCHEN_EMAIL);

    $this->travel(30)->minutes();
    lcCode($this, LoginGuard::Kitchen, $code)
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => 'コードの期限が切れました。もう一度ログインしてください']);

    $this->get('/kitchen/login/code')->assertRedirect(route('public.kitchen.login'));
    $this->assertGuest('kitchen');
});

it('送り直しとログインし直しは、60 秒あけて同じコードを送り、どの回のコードでも入れる。待ちの間はログインの画面からコードの画面へ戻す', function (): void {
    KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);
    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL)->assertRedirect(route('public.kitchen.login.code'));
    $code = lcSentCode(LC_KITCHEN_EMAIL);

    // 60 秒の中は送らない
    $this->post('/kitchen/login/code/resend')
        ->assertRedirect(route('public.kitchen.login.code'))
        ->assertSessionHasErrors(['code' => '1 分たってから送り直してください']);
    expect(lcMails(LC_KITCHEN_EMAIL))->toHaveCount(1);

    $this->travel(61)->seconds();
    $this->post('/kitchen/login/code/resend')
        ->assertRedirect(route('public.kitchen.login.code'))
        ->assertSessionHas('notice.text', 'コードを送り直しました');

    // 待ちの間は、ログインの画面を開くとコードの画面へ。ログインし直しても新しいコードを作らない
    $this->get('/kitchen/login')->assertRedirect(route('public.kitchen.login.code'));
    $this->travel(61)->seconds();
    $this->post('/kitchen/login', ['email' => LC_KITCHEN_EMAIL, 'password' => 'password'])->assertRedirect(route('public.kitchen.login.code'));

    expect(array_map(fn (LoginCodeMail $mail): string => $mail->code, lcMails(LC_KITCHEN_EMAIL)))->toBe([$code, $code, $code]);
    lcCode($this, LoginGuard::Kitchen, $code)->assertRedirect(route('kitchen.home'));
    $this->assertAuthenticated('kitchen');
});

it('「ログインの画面へ戻る」で待ちを消し、ログインの画面を開ける', function (): void {
    KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);
    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL)->assertRedirect(route('public.kitchen.login.code'));

    $this->post('/kitchen/login/code/cancel')->assertRedirect(route('public.kitchen.login'));
    $this->get('/kitchen/login')->assertOk();
    lcCode($this, LoginGuard::Kitchen, lcSentCode(LC_KITCHEN_EMAIL))->assertRedirect(route('public.kitchen.login'));
    $this->assertGuest('kitchen');
});

it('別のアカウントの信じた端末の cookie では、コードを聞く', function (): void {
    $other = Operator::factory()->create(['email' => 'other@hirutasu.example.jp']);
    Operator::factory()->create(['email' => LC_OPS_EMAIL]);
    $this->withCookies(TrustedDeviceCookie::for($other));

    lcLogin($this, LoginGuard::Operator, LC_OPS_EMAIL)->assertRedirect(route('public.ops.login.code'));

    $this->assertGuest('operator');
    expect(lcMails(LC_OPS_EMAIL))->toHaveCount(1);
});

it('メールを送れないときは入れず、待ちを置かず、アラートは 10 分に 1 回', function (): void {
    // 送り手は本物（array）。宛先の形を誤らせて、送るときに例外を起こす。アラートはキューに積まれた物を見る
    Mail::swap(new MailManager(app()));
    Queue::fake();
    config(['hirutasu.alert_email' => 'alert@hirutasu.example.jp']);
    Operator::factory()->create(['email' => 'taro..yamada@hirutasu.example.jp']);

    lcLogin($this, LoginGuard::Operator, 'taro..yamada@hirutasu.example.jp')
        ->assertRedirect(route('public.ops.login'))
        ->assertSessionHasErrors(['email' => 'メールを送れませんでした。時間をおいてから、もう一度ためしてください']);
    $this->get('/ops/login/code')->assertRedirect(route('public.ops.login'));
    lcLogin($this, LoginGuard::Operator, 'taro..yamada@hirutasu.example.jp')->assertRedirect(route('public.ops.login'));

    $this->assertGuest('operator');
    $alerts = [];
    Queue::assertPushed(SendQueuedMailable::class, function (SendQueuedMailable $job) use (&$alerts): bool {
        if ($job->mailable instanceof AlertMail) {
            $alerts[] = $job->mailable->alertSubject.$job->mailable->alertBody;
        }

        return true;
    });
    expect($alerts)->toHaveCount(1)
        ->and($alerts[0])->toStartWith('ログインの確認コードを送れませんでした')
        ->and($alerts[0])->not->toContain('taro..yamada');
});

it('待ちの間にログインを止めたら、正しいコードでも入れない', function (): void {
    $account = KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);
    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL)->assertRedirect(route('public.kitchen.login.code'));

    kitchenDisable($account);

    lcCode($this, LoginGuard::Kitchen, lcSentCode(LC_KITCHEN_EMAIL))
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => 'もう一度ログインしてください']);
    $this->assertGuest('kitchen');
    expect(TrustedDevice::query()->count())->toBe(0);
});

it('運営者: コードを待っている間に止めて戻されたら、そのコードでは入れない', function (): void {
    $operator = Operator::factory()->create(['email' => LC_OPS_EMAIL]);
    lcLogin($this, LoginGuard::Operator, LC_OPS_EMAIL)->assertRedirect(route('public.ops.login.code'));
    $pending = session()->all();

    // 別の運営者が、別のブラウザで止めて戻す
    session()->flush();
    $this->actingAs(Operator::factory()->create(), 'operator');
    $this->post(route('ops.operators.disable', $operator))->assertSessionHas('notice.text', '停止しました');
    $this->post(route('ops.operators.enable', $operator))->assertSessionHas('notice.text', '再開しました');

    session()->flush();
    session()->put($pending);
    Auth::forgetGuards();
    lcCode($this, LoginGuard::Operator, lcSentCode(LC_OPS_EMAIL))
        ->assertRedirect(route('public.ops.login'))
        ->assertSessionHasErrors(['email' => 'もう一度ログインしてください']);
    $this->assertGuest('operator');
    expect(TrustedDevice::query()->count())->toBe(0);
});

it('待ちの間にパスワードが変わったら、正しいコードでも入れない', function (): void {
    $operator = Operator::factory()->create(['email' => LC_OPS_EMAIL]);
    lcLogin($this, LoginGuard::Operator, LC_OPS_EMAIL)->assertRedirect(route('public.ops.login.code'));

    $operator->forceFill(['password' => Hash::make('changed-password-1')])->save();

    lcCode($this, LoginGuard::Operator, lcSentCode(LC_OPS_EMAIL))
        ->assertRedirect(route('public.ops.login'))
        ->assertSessionHasErrors(['email' => 'もう一度ログインしてください']);
    $this->assertGuest('operator');
});

it('パスワードが合った時とコードが合った時に、セッションの id を作り直す', function (): void {
    KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);
    $name = config()->string('session.cookie');

    $this->get('/kitchen/login')->assertOk();
    $before = session()->getId();
    $this->withCookie($name, $before)
        ->post('/kitchen/login', ['email' => LC_KITCHEN_EMAIL, 'password' => 'password'])
        ->assertRedirect(route('public.kitchen.login.code'));
    $pending = session()->getId();

    $this->withCookie($name, $pending)
        ->post('/kitchen/login/code', ['code' => lcSentCode(LC_KITCHEN_EMAIL)])
        ->assertRedirect(route('kitchen.home'));

    expect($pending)->not->toBe($before)
        ->and(session()->getId())->not->toBe($pending);
});

it('切る口を切ると、新しい端末でもコードなしで入る', function (): void {
    config(['hirutasu.login_code.enabled' => false]);
    $account = KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);

    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL)->assertRedirect(route('kitchen.home'));

    $this->assertAuthenticatedAs($account, 'kitchen');
    Mail::assertNothingSent();
    expect(TrustedDevice::query()->count())->toBe(0);
});

it('待ちのあるブラウザでパスワードを決め直すと、待ちを消し、ログインの画面に知らせを出す（:dataset）', function (LoginGuard $guard, Closure $make): void {
    $account = $make();
    lcLogin($this, $guard, $account->email)->assertRedirect(route($guard->codeRoute()));

    if ($guard === LoginGuard::Kitchen) {
        $token = Password::broker('kitchen_accounts')->createToken($account);
        $this->post('/kitchen/reset/check', ['token' => $token, 'email' => $account->email])->assertRedirect(route('public.kitchen.reset'));
        $this->post('/kitchen/reset', ['password' => 'new-password-123'])->assertRedirect(route('public.kitchen.login'));
    } else {
        $token = Password::broker('operators')->createToken($account);
        $link = ['url' => route('public.ops.reset', ['token' => $token, 'email' => $account->email]), 'token' => $token, 'email' => $account->email];
        opsLinkPost('/ops/reset', $link, ['password' => 'new-password-123'])->assertRedirect(route('public.ops.login'));
    }

    $this->get(lcLoginPath($guard))->assertOk()->assertSee('パスワードを決めました');
    $this->get(route($guard->codeRoute()))->assertRedirect(route($guard->loginRoute()));
})->with('login code guards');

it('1 時間に送れる数を超えると、送り直しても送らず、待ちを消してログインの画面に断りを出す', function (): void {
    config(['hirutasu.login_code.sends_per_hour' => 1]);
    KitchenAccount::factory()->create(['email' => LC_KITCHEN_EMAIL]);
    lcLogin($this, LoginGuard::Kitchen, LC_KITCHEN_EMAIL)->assertRedirect(route('public.kitchen.login.code'));

    $this->travel(61)->seconds();
    $this->post('/kitchen/login/code/resend')
        ->assertRedirect(route('public.kitchen.login'))
        ->assertSessionHasErrors(['email' => LC_LIMITED]);

    expect(lcMails(LC_KITCHEN_EMAIL))->toHaveCount(1);
    $this->get('/kitchen/login')->assertOk();
});

it('信じた端末でも、最後に使ってから 365 日を過ぎたら、コードを聞く', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'));
    $operator = Operator::factory()->create(['email' => LC_OPS_EMAIL]);
    $this->withCookies(TrustedDeviceCookie::for($operator));

    $this->travel(365)->days();
    $this->travel(1)->seconds();
    lcLogin($this, LoginGuard::Operator, LC_OPS_EMAIL)->assertRedirect(route('public.ops.login.code'));

    $this->assertGuest('operator');
    expect(lcMails(LC_OPS_EMAIL))->toHaveCount(1);
});
