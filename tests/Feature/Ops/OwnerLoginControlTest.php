<?php

declare(strict_types=1);

use App\Auth\DeviceCookie;
use App\Auth\LoginGuard;
use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Mail\Kitchen\PasswordResetMail;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Tests\Support\TrustedDeviceCookie;
use Tests\TestCase;

uses(RefreshDatabase::class);

// 運営者が店のオーナーのログインを止める・戻す（設計書 §6-1 O-7）。
// 止めたら今のセッションも切る（kitchen_accounts.login_version・App\Auth\KitchenLoginVersion）。パスワードの再設定でも切る。

/** オーナーのログインのメール */
const OLC_EMAIL = 'owner@hirutasu.example.jp';

/**
 * オーナーのログインの監査の行（古い順）。
 *
 * @return list<AuditLog>
 */
function olcAudits(): array
{
    /** @var list<AuditLog> */
    return AuditLog::query()->where('target_type', 'kitchen_account')->orderBy('id')->get()->all();
}

/**
 * ログインの画面を開いてから、パスワードで入る（信じた端末の cookie を付ける。止めると端末は消えるので、毎回作る・D-102）。
 */
function olcLogin(TestCase $test): void
{
    Auth::forgetGuards();
    $test->withCookies(TrustedDeviceCookie::for(KitchenAccount::query()->where('email', OLC_EMAIL)->sole()));
    $test->get('/kitchen/login')->assertOk();
    $test->post('/kitchen/login', ['email' => OLC_EMAIL, 'password' => 'password'])->assertRedirect('/kitchen');
}

/**
 * 運営者として 1 回だけ送る（オーナーの guard は次の要求で読み直す）。
 */
function olcOperatorPost(TestCase $test, Operator $operator, string $path): void
{
    $test->actingAs($operator, 'operator')->post($path)->assertRedirect();
    Auth::forgetGuards();
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
    $this->kitchen = Kitchen::factory()->create();
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id, 'email' => OLC_EMAIL]);
});

describe('止める・戻す', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('止めると disabled_at を立て、ログインの版と remember の token を替え、監査を 1 行書く。店の状態は変えない', function (): void {
        $other = KitchenAccount::factory()->create();
        $rememberBefore = $this->owner->remember_token;
        $this->travelTo(CarbonImmutable::parse('2026-12-10 03:04:05', 'UTC'));

        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-login/disable")
            ->assertRedirect("/ops/kitchens/{$this->kitchen->id}")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'owner-login'
                && $notice['text'] === 'オーナーのログインを止めました'
                && $notice['tone'] === 'quiet');

        $this->owner->refresh();
        expect($this->owner->disabled_at?->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-10 03:04:05')
            ->and($this->owner->login_version)->toBe(1)
            ->and($this->owner->remember_token)->not->toBe($rememberBefore)
            ->and($this->kitchen->refresh()->status)->toBe(KitchenStatus::Draft)
            ->and($other->refresh()->disabled_at)->toBeNull()
            ->and($other->login_version)->toBe(0);

        $audits = olcAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('kitchen_account.disabled')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $this->owner->id)
            // metadata は店の id だけ（メール・氏名・電話を書かない）
            ->and($audits[0]->metadata)->toBe(['detail' => ['kitchenId' => $this->kitchen->id]]);
    });

    it('戻すと disabled_at を外し、監査を 1 行書く。ログインの版は戻さない。押し直しても版も監査も変えない', function (): void {
        kitchenDisable($this->owner);

        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-login/enable")
            ->assertRedirect("/ops/kitchens/{$this->kitchen->id}")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'owner-login'
                && $notice['text'] === 'オーナーのログインを戻しました'
                && $notice['tone'] === 'ok');

        $this->owner->refresh();
        expect($this->owner->disabled_at)->toBeNull()
            ->and($this->owner->login_version)->toBe(0);

        $audits = olcAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('kitchen_account.enabled')
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $this->owner->id)
            ->and($audits[0]->metadata)->toBe(['detail' => ['kitchenId' => $this->kitchen->id]]);

        // 戻してあるログインを戻すと「もう戻してあります」と出し、版も監査も変えない
        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-login/enable")
            ->assertRedirect("/ops/kitchens/{$this->kitchen->id}")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'owner-login' && $notice['text'] === 'もう戻してあります');

        $this->owner->refresh();
        expect($this->owner->disabled_at)->toBeNull()
            ->and($this->owner->login_version)->toBe(0)
            ->and(olcAudits())->toHaveCount(1);
    });

    it('止めてあるログインをもう一度止めると「もう止めてあります」と出し、行も監査も書かない', function (): void {
        kitchenDisable($this->owner);
        $this->owner->refresh();
        $before = [$this->owner->disabled_at?->format('Y-m-d H:i:s.u'), $this->owner->login_version, $this->owner->remember_token];
        $this->travelTo(CarbonImmutable::parse('2026-12-31 00:00:00', 'UTC'));

        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-login/disable")
            ->assertRedirect("/ops/kitchens/{$this->kitchen->id}")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'owner-login' && $notice['text'] === 'もう止めてあります');

        $this->owner->refresh();
        expect([$this->owner->disabled_at?->format('Y-m-d H:i:s.u'), $this->owner->login_version, $this->owner->remember_token])->toBe($before)
            ->and(olcAudits())->toBe([]);
    });
});

describe('今のセッション', function (): void {
    it('止めると、ログインしているオーナーの次の要求は /kitchen/login へ。戻しても前のセッションでは入れず、ログインし直せば入れる', function (): void {
        olcLogin($this);
        $this->get('/kitchen')->assertOk();

        olcOperatorPost($this, $this->operator, "/ops/kitchens/{$this->kitchen->id}/owner-login/disable");
        $this->get('/kitchen')->assertRedirect('/kitchen/login');

        // 止めている間は、パスワードでも入れない
        Auth::forgetGuards();
        $this->post('/kitchen/login', ['email' => OLC_EMAIL, 'password' => 'password'])->assertRedirect(route('public.kitchen.login'));
        $this->assertGuest('kitchen');

        olcOperatorPost($this, $this->operator, "/ops/kitchens/{$this->kitchen->id}/owner-login/enable");

        // 戻しても、止める前のセッション（版 0）は切れる。ログアウトしてログインへ
        $this->get('/kitchen')->assertRedirect('/kitchen/login');
        $this->assertGuest('kitchen');
        expect(session()->has('kitchen_login_version'))->toBeFalse();

        // ログインし直せば入れる（版 1 を写す）
        olcLogin($this);
        expect(session('kitchen_login_version'))->toBe(1);
        Auth::forgetGuards();
        $this->get('/kitchen')->assertOk();
    });

    it('止めて戻した後は、止める前の「ログインしたまま」の cookie でも入れない', function (): void {
        $recaller = Auth::guard('kitchen')->getRecallerName();
        $this->withCookies(TrustedDeviceCookie::for($this->owner));
        $this->get('/kitchen/login')->assertOk();
        $login = $this->post('/kitchen/login', ['email' => OLC_EMAIL, 'password' => 'password'])
            ->assertRedirect('/kitchen');

        // 先に確かめる: cookie だけで入り直せる（セッションを捨てても入れる）
        $cookie = $login->getCookie($recaller);
        expect($cookie)->not->toBeNull();
        $value = (string) $cookie?->getValue();

        session()->flush();
        Auth::forgetGuards();
        $this->withCookie($recaller, $value)->get('/kitchen')->assertOk();

        olcOperatorPost($this, $this->operator, "/ops/kitchens/{$this->kitchen->id}/owner-login/disable");
        olcOperatorPost($this, $this->operator, "/ops/kitchens/{$this->kitchen->id}/owner-login/enable");

        session()->flush();
        Auth::forgetGuards();
        $this->withCookie($recaller, $value)->get('/kitchen')->assertRedirect('/kitchen/login');
        $this->assertGuest('kitchen');
    });

    it('前の版のセッションを切っても、入り直した別の端末の「ログインしたまま」は消さない', function (): void {
        $recaller = Auth::guard('kitchen')->getRecallerName();

        // 端末 A: 止める前にログインしたセッション（版 0）
        olcLogin($this);
        $sessionA = session()->all();

        olcOperatorPost($this, $this->operator, "/ops/kitchens/{$this->kitchen->id}/owner-login/disable");
        olcOperatorPost($this, $this->operator, "/ops/kitchens/{$this->kitchen->id}/owner-login/enable");

        // 端末 C: 戻した後に「ログインしたまま」で入る（版 1）。止めたときに信じた端末は消えたので、C の端末を作る
        session()->flush();
        Auth::forgetGuards();
        $this->withCookies(TrustedDeviceCookie::for($this->owner));
        $this->get('/kitchen/login')->assertOk();
        $login = $this->post('/kitchen/login', ['email' => OLC_EMAIL, 'password' => 'password'])
            ->assertRedirect('/kitchen');
        $cookie = $login->getCookie($recaller);
        expect($cookie)->not->toBeNull();
        $value = (string) $cookie?->getValue();
        $rememberC = $this->owner->refresh()->remember_token;

        // 端末 A の古いセッションで 1 回要求する → A だけが切れる
        session()->flush();
        session()->put($sessionA);
        Auth::forgetGuards();
        $this->get('/kitchen')->assertRedirect('/kitchen/login');
        $this->assertGuest('kitchen');
        expect($this->owner->refresh()->remember_token)->toBe($rememberC);

        // 端末 C は cookie だけで入れる（セッションを捨てても入れる）
        session()->flush();
        Auth::forgetGuards();
        $this->withCookie($recaller, $value)->get('/kitchen')->assertOk();
        $this->assertAuthenticatedAs($this->owner, 'kitchen');
    });

    it('パスワードを決め直すと、ログインの版を上げ、前からのセッションは /kitchen/login へ', function (): void {
        Mail::fake();
        olcLogin($this);
        $this->get('/kitchen')->assertOk();

        // 再設定のメールのリンクから、パスワードを決め直す
        $this->get('/kitchen/forgot')->assertOk();
        $this->post('/kitchen/forgot', ['email' => OLC_EMAIL])->assertRedirect();
        $mail = Mail::queued(PasswordResetMail::class)->first();
        expect($mail)->toBeInstanceOf(PasswordResetMail::class);
        assert($mail instanceof PasswordResetMail);
        parse_str((string) parse_url($mail->resetUrl, PHP_URL_QUERY), $query);
        $this->get($mail->resetUrl)->assertOk();
        $this->post('/kitchen/reset/check', ['token' => $query['token'], 'email' => $query['email']])->assertRedirect(route('public.kitchen.reset'));
        $reset = $this->post('/kitchen/reset', ['password' => 'new-password-123'])->assertRedirect(route('public.kitchen.login'));
        $device = DeviceCookie::name(LoginGuard::Kitchen);

        expect($this->owner->refresh()->login_version)->toBe(1);

        Auth::forgetGuards();
        $this->get('/kitchen')->assertRedirect('/kitchen/login');
        $this->assertGuest('kitchen');

        // 決め直した端末（リンクを開いた端末は信じた端末になる）で、新しいパスワードでログインし直せば入れる
        Auth::forgetGuards();
        $this->withCookie($device, (string) $reset->getCookie($device)?->getValue())
            ->post('/kitchen/login', ['email' => OLC_EMAIL, 'password' => 'new-password-123'])->assertRedirect('/kitchen');
        Auth::forgetGuards();
        $this->get('/kitchen')->assertOk();
    });

    it('版を持たないセッションは版 0 とみなす。止めて戻した後（版 1）は切り、版を写さない', function (): void {
        // Login の知らせを通らないログイン（actingAs）は、セッションに版を持たない。版 0 のアカウントなら通す
        $this->actingAs($this->owner, 'kitchen');
        $this->get('/kitchen')->assertOk();
        expect(session()->has('kitchen_login_version'))->toBeFalse();

        olcOperatorPost($this, $this->operator, "/ops/kitchens/{$this->kitchen->id}/owner-login/disable");
        olcOperatorPost($this, $this->operator, "/ops/kitchens/{$this->kitchen->id}/owner-login/enable");
        expect($this->owner->refresh()->login_version)->toBe(1);

        // 版を持たないまま要求が無い間に止める→戻すを済ませても、次の要求で切る（今の版を写して通さない）
        session()->forget('kitchen_login_version');
        $this->actingAs($this->owner, 'kitchen');
        $this->get('/kitchen')->assertRedirect('/kitchen/login');
        $this->assertGuest('kitchen');
        expect(session()->has('kitchen_login_version'))->toBeFalse();
    });

    it('ほかの店のオーナーのセッションは切らない', function (): void {
        $otherKitchen = Kitchen::factory()->create();
        $otherOwner = KitchenAccount::factory()->create(['kitchen_id' => $otherKitchen->id, 'email' => 'other@hirutasu.example.jp']);

        Auth::forgetGuards();
        $this->withCookies(TrustedDeviceCookie::for($otherOwner))
            ->post('/kitchen/login', ['email' => 'other@hirutasu.example.jp', 'password' => 'password'])->assertRedirect('/kitchen');

        olcOperatorPost($this, $this->operator, "/ops/kitchens/{$this->kitchen->id}/owner-login/disable");

        $this->get('/kitchen')->assertOk();
        $this->assertAuthenticatedAs($otherOwner, 'kitchen');
    });
});
