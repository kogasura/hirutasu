<?php

declare(strict_types=1);

use App\Auth\DeviceCookie;
use App\Auth\LoginGuard;
use App\Mail\LoginCodeMail;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenSignup;
use App\Models\Operator;
use App\Models\TrustedDevice;
use App\Services\Ops\OperatorInvitation;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\Support\TrustedDeviceCookie;

uses(RefreshDatabase::class);

// 信じた端末（D-105・設計書 §10-5）。メールのリンクの後に信じる・止める・決め直しで消す・数の上限・「ログインしたまま」で延ばす。
// 新しい端末の確認コードは LoginCodeTest。

beforeEach(function (): void {
    Mail::fake();
});

/** そのアカウントの信じた端末の数 */
function tdCount(KitchenAccount|Operator $account): int
{
    return TrustedDevice::query()->where(LoginGuard::of($account)->deviceColumn(), $account->id)->count();
}

/**
 * 返事の端末の cookie が、そのアカウントの信じた端末の行に当たることを確かめ、トークンを返す。
 */
function tdIssued(TestResponse $response, KitchenAccount|Operator $account): string
{
    $guard = LoginGuard::of($account);
    $token = (string) $response->getCookie(DeviceCookie::name($guard))?->getValue();

    expect($token)->not->toBe('')
        ->and(TrustedDevice::query()->where('token_hash', app(Tokens::class)->hash($token))->value($guard->deviceColumn()))->toBe($account->id);

    return $token;
}

/** 端末を信じた監査の行の via（古い順） */
function tdAuditVia(string $action): array
{
    return AuditLog::query()->where('action', $action)->orderBy('id')->pluck('metadata')->map(fn (?array $metadata): mixed => $metadata['detail']['via'] ?? null)->all();
}

it('お店の登録でパスワードを決めると、その端末を信じる', function (): void {
    $token = Tokens::generate();
    $signup = new KitchenSignup;
    $signup->forceFill([
        'email' => 'owner@hirutasu.example.jp',
        'token_hash' => app(Tokens::class)->hash($token),
        'consent_version' => '2026-12-01',
        'consent_at' => CarbonImmutable::now('UTC'),
        'expires_at' => CarbonImmutable::now('UTC')->addDay(),
        'created_at' => CarbonImmutable::now('UTC'),
    ]);
    $signup->save();

    $response = $this->post('/kitchen/welcome/password', ['token' => $token, 'password' => 'abcdefghijkl', 'password_confirmation' => 'abcdefghijkl'])
        ->assertRedirect('/kitchen/setup');

    $account = KitchenAccount::query()->sole();
    tdIssued($response, $account);
    expect(tdCount($account))->toBe(1)
        ->and(tdAuditVia('kitchen_account.device_trusted'))->toBe(['signup']);
});

it('運営者の招待でパスワードを決めると、その端末を信じる', function (): void {
    $operator = app(OperatorInvitation::class)->invite('ops@hirutasu.example.jp', null);
    $token = Password::broker('operator_invites')->createToken($operator);

    $response = $this->post('/ops/welcome', ['token' => $token, 'email' => 'ops@hirutasu.example.jp', 'password' => 'first-password'])
        ->assertRedirect(route('public.ops.login'));

    tdIssued($response, $operator);
    expect(tdCount($operator))->toBe(1)
        ->and(tdAuditVia('operator.device_trusted'))->toBe(['invite']);
});

it('運営者がパスワードを決め直すと、その人の信じた端末を全部消し、決め直した端末だけを信じる。ほかの人の端末は残す', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    $other = Operator::factory()->create(['email' => 'other@hirutasu.example.jp']);
    $old = TrustedDeviceCookie::for($operator);
    TrustedDeviceCookie::for($operator);
    TrustedDeviceCookie::for($other);
    $token = Password::broker('operators')->createToken($operator);

    $response = $this->post('/ops/reset', ['token' => $token, 'email' => 'ops@hirutasu.example.jp', 'password' => 'new-password-1'])
        ->assertRedirect(route('public.ops.login'));

    $new = tdIssued($response, $operator);
    expect(tdCount($operator))->toBe(1)
        ->and(tdCount($other))->toBe(1)
        ->and($new)->not->toBe(array_values($old)[0])
        ->and(tdAuditVia('operator.device_trusted'))->toBe(['reset']);
});

it('お店がパスワードを決め直すと、その人の信じた端末を全部消し、決め直した端末だけを信じる', function (): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    $other = KitchenAccount::factory()->create(['email' => 'other@hirutasu.example.jp']);
    TrustedDeviceCookie::for($account);
    TrustedDeviceCookie::for($other);
    $token = Password::broker('kitchen_accounts')->createToken($account);

    $this->post('/kitchen/reset/check', ['token' => $token, 'email' => 'owner@hirutasu.example.jp'])->assertRedirect(route('public.kitchen.reset'));
    $response = $this->post('/kitchen/reset', ['password' => 'new-password-123'])->assertRedirect(route('public.kitchen.login'));

    tdIssued($response, $account->refresh());
    expect(tdCount($account))->toBe(1)
        ->and(tdCount($other))->toBe(1)
        ->and($account->login_version)->toBe(1)
        ->and(tdAuditVia('kitchen_account.device_trusted'))->toBe(['reset']);
});

it('使えない token で決め直そうとしても、信じた端末は消さず、増やさない', function (): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    TrustedDeviceCookie::for($account);
    Password::broker('kitchen_accounts')->createToken($account);

    $this->post('/kitchen/reset/check', ['token' => str_repeat('0', 64), 'email' => 'owner@hirutasu.example.jp'])->assertRedirect(route('public.kitchen.forgot'));
    $this->post('/kitchen/reset', ['password' => 'new-password-123'])->assertRedirect(route('public.kitchen.forgot'));

    expect(tdCount($account))->toBe(1)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('11 台目を信じると、最後に使ったのがいちばん古い端末を消し、10 台のまま', function (): void {
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);

    // 1 日ずつずらして 10 台
    for ($day = 1; $day <= 10; $day++) {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC')->addDays($day));
        TrustedDeviceCookie::for($account);
    }

    $ids = TrustedDevice::query()->orderBy('last_used_at')->pluck('id')->all();

    // 新しい端末で、コードが合って 11 台目を信じる
    $this->travelTo(CarbonImmutable::parse('2026-12-20 00:00:00', 'UTC'));
    $this->post('/kitchen/login', ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'])->assertRedirect(route('public.kitchen.login.code'));
    $code = Mail::sent(LoginCodeMail::class)->sole()->code;
    $response = $this->post('/kitchen/login/code', ['code' => $code])->assertRedirect('/kitchen');

    tdIssued($response, $account);
    expect(tdCount($account))->toBe(10)
        ->and(TrustedDevice::query()->whereKey($ids[0])->exists())->toBeFalse()
        ->and(TrustedDevice::query()->whereKey($ids[1])->exists())->toBeTrue();
});

it('運営者を止める・お店のログインを止めると、その人の信じた端末を全部消す。ほかの人の端末は残す', function (): void {
    $me = Operator::factory()->create(['email' => 'me@hirutasu.example.jp']);
    $target = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    $kitchen = Kitchen::factory()->create();
    $owner = KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id, 'email' => 'owner@hirutasu.example.jp']);
    $otherOwner = KitchenAccount::factory()->create(['email' => 'other@hirutasu.example.jp']);
    foreach ([$me, $target, $owner, $otherOwner] as $account) {
        TrustedDeviceCookie::for($account);
    }

    $this->actingAs($me, 'operator')->post(route('ops.operators.disable', $target))->assertRedirect();
    $this->actingAs($me, 'operator')->post(route('ops.kitchens.owner_login.disable', $kitchen))->assertRedirect();

    expect(tdCount($target))->toBe(0)
        ->and(tdCount($owner))->toBe(0)
        ->and(tdCount($me))->toBe(1)
        ->and(tdCount($otherOwner))->toBe(1);
});

it('お店が「ログインしたまま」の cookie で入り直すと、信じた端末の期限を延ばし、端末の cookie を出し直す。別のアカウントの端末は延ばさない', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'));
    $account = KitchenAccount::factory()->create(['email' => 'owner@hirutasu.example.jp']);
    $other = KitchenAccount::factory()->create(['email' => 'other@hirutasu.example.jp']);
    $device = DeviceCookie::name(LoginGuard::Kitchen);
    $recaller = Auth::guard('kitchen')->getRecallerName();
    $mine = TrustedDeviceCookie::for($account);
    $theirs = TrustedDeviceCookie::for($other);

    $remember = (string) $this->withCookies($mine)
        ->post('/kitchen/login', ['email' => 'owner@hirutasu.example.jp', 'password' => 'password'])
        ->assertRedirect('/kitchen')
        ->getCookie($recaller)?->getValue();

    // 100 日後、セッションを捨てて「ログインしたまま」の cookie で開く（テストでは cookie の積み置きが要求をまたいで残るので、先に空ける）
    $this->travelTo(CarbonImmutable::parse('2027-03-11 00:00:00', 'UTC'));
    session()->flush();
    Auth::forgetGuards();
    Cookie::flushQueuedCookies();
    $refreshed = $this->withCookie($recaller, $remember)->get('/kitchen')->assertOk()->getCookie($device);

    expect($refreshed?->getValue())->toBe($mine[$device])
        ->and($refreshed?->getExpiresTime())->toBe(now()->addDays(365)->getTimestamp())
        ->and(TrustedDevice::query()->where('kitchen_account_id', $account->id)->sole()->last_used_at->equalTo(CarbonImmutable::now('UTC')))->toBeTrue();

    // 別のアカウントの端末の cookie では、何も延ばさない
    $this->travelTo(CarbonImmutable::parse('2027-03-13 00:00:00', 'UTC'));
    session()->flush();
    Auth::forgetGuards();
    Cookie::flushQueuedCookies();
    $this->withCookies([...$theirs, $recaller => $remember])->get('/kitchen')->assertOk()->assertCookieMissing($device);
    expect(TrustedDevice::query()->where('kitchen_account_id', $other->id)->sole()->last_used_at->format('Y-m-d'))->toBe('2026-12-01');
});
