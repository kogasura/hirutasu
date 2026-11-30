<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Mail\Kitchen\PasswordResetMail;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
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
 * ログインの画面を開いてから、パスワードで入る。
 */
function olcLogin(TestCase $test): void
{
    Auth::forgetGuards();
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

describe('ログイン', function (): void {
    it('運営者でなければ運営者のログインへ戻し、何も変えない', function (?string $who, string $suffix): void {
        $disabled = $suffix === '/enable';

        if ($disabled) {
            kitchenDisable($this->owner);
        }

        if ($who === 'kitchen') {
            $this->actingAs(KitchenAccount::factory()->create(), 'kitchen');
        }

        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-login{$suffix}")->assertRedirect('/ops/login');

        $this->owner->refresh();
        expect($this->owner->disabled_at !== null)->toBe($disabled)
            ->and($this->owner->login_version)->toBe(0)
            ->and(olcAudits())->toBe([]);
    })->with([
        'ログインしていない' => [null],
        '店のオーナー（kitchen の guard）' => ['kitchen'],
    ])->with(['/disable', '/enable']);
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

    it('戻すと disabled_at を外し、監査を 1 行書く。ログインの版は戻さない', function (): void {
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

    it('止めていないログインを戻すと「もう戻してあります」と出し、行も監査も書かない', function (): void {
        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-login/enable")
            ->assertRedirect("/ops/kitchens/{$this->kitchen->id}")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'owner-login' && $notice['text'] === 'もう戻してあります');

        $this->owner->refresh();
        expect($this->owner->disabled_at)->toBeNull()
            ->and($this->owner->login_version)->toBe(0)
            ->and(olcAudits())->toBe([]);
    });

    it('オーナーのログインの無い店・無い店・消した店は 404', function (string $suffix): void {
        $empty = Kitchen::factory()->create();
        $deleted = Kitchen::factory()->create(['deleted_at' => CarbonImmutable::parse('2026-11-20 00:00:00')]);

        $this->post("/ops/kitchens/{$empty->id}/owner-login{$suffix}")->assertNotFound();
        $this->post("/ops/kitchens/999999/owner-login{$suffix}")->assertNotFound();
        $this->post("/ops/kitchens/{$deleted->id}/owner-login{$suffix}")->assertNotFound();

        expect(olcAudits())->toBe([]);
    })->with(['/disable', '/enable']);
});

describe('詳細の画面', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('入れるオーナーには「オーナーのログインを止める」を 2 回押す形で出す', function (): void {
        $this->get("/ops/kitchens/{$this->kitchen->id}")
            ->assertOk()
            ->assertSeeInOrder(['オーナーのログイン', '入れます'])
            ->assertSee('action="'.route('ops.kitchens.owner_login.disable', $this->kitchen).'"', false)
            ->assertSee('data-label="オーナーのログインを止める"', false)
            ->assertDontSee('action="'.route('ops.kitchens.owner_login.enable', $this->kitchen).'"', false);
    });

    it('止めたオーナーには「止めています」と「オーナーのログインを戻す」を出す', function (): void {
        kitchenDisable($this->owner);

        $this->get("/ops/kitchens/{$this->kitchen->id}")
            ->assertOk()
            ->assertSee('<span class="state state--alert">止めています</span>', false)
            ->assertSee('action="'.route('ops.kitchens.owner_login.enable', $this->kitchen).'"', false)
            ->assertSee('data-label="オーナーのログインを戻す"', false)
            ->assertSee('data-confirm="もう一度押すと戻します"', false)
            ->assertDontSee('action="'.route('ops.kitchens.owner_login.disable', $this->kitchen).'"', false);
    });

    it('オーナーのログインの無い店には、止める・戻すを出さない', function (): void {
        $empty = Kitchen::factory()->create();

        $this->get("/ops/kitchens/{$empty->id}")
            ->assertOk()
            ->assertDontSee('/owner-login/', false);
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
        $this->get('/kitchen/login')->assertOk();
        $login = $this->post('/kitchen/login', ['email' => OLC_EMAIL, 'password' => 'password', 'remember' => '1'])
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

        // 端末 C: 戻した後に「ログインしたまま」で入る（版 1）
        session()->flush();
        Auth::forgetGuards();
        $this->get('/kitchen/login')->assertOk();
        $login = $this->post('/kitchen/login', ['email' => OLC_EMAIL, 'password' => 'password', 'remember' => '1'])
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
        $this->post('/kitchen/reset', ['password' => 'new-password-123'])->assertRedirect(route('public.kitchen.login'));

        expect($this->owner->refresh()->login_version)->toBe(1);

        Auth::forgetGuards();
        $this->get('/kitchen')->assertRedirect('/kitchen/login');
        $this->assertGuest('kitchen');

        // 新しいパスワードでログインし直せば入れる
        Auth::forgetGuards();
        $this->post('/kitchen/login', ['email' => OLC_EMAIL, 'password' => 'new-password-123'])->assertRedirect('/kitchen');
        Auth::forgetGuards();
        $this->get('/kitchen')->assertOk();
    });

    it('別の端末でパスワードを決め直すと、ログインしていた端末の次の要求は /kitchen/login へ', function (): void {
        Mail::fake();

        // 端末 A: 決め直す前にログインしたセッション（版 0）
        olcLogin($this);
        $this->get('/kitchen')->assertOk();
        $sessionA = session()->all();

        // 端末 B: ログインしていない別のセッションで、再設定のメールのリンクからパスワードを決め直す
        session()->flush();
        Auth::forgetGuards();
        $this->get('/kitchen/forgot')->assertOk();
        $this->post('/kitchen/forgot', ['email' => OLC_EMAIL])->assertRedirect();
        $mail = Mail::queued(PasswordResetMail::class)->first();
        expect($mail)->toBeInstanceOf(PasswordResetMail::class);
        assert($mail instanceof PasswordResetMail);
        parse_str((string) parse_url($mail->resetUrl, PHP_URL_QUERY), $query);
        $this->get($mail->resetUrl)->assertOk();
        $this->post('/kitchen/reset/check', ['token' => $query['token'], 'email' => $query['email']])->assertRedirect(route('public.kitchen.reset'));
        $this->post('/kitchen/reset', ['password' => 'new-password-123'])->assertRedirect(route('public.kitchen.login'));
        $this->assertGuest('kitchen');

        expect($this->owner->refresh()->login_version)->toBe(1)
            ->and($this->owner->disabled_at)->toBeNull();

        // 端末 A の古いセッションで 1 回要求する → 切れて、セッションから版も消える
        session()->flush();
        session()->put($sessionA);
        Auth::forgetGuards();
        $this->get('/kitchen')->assertRedirect('/kitchen/login');
        $this->assertGuest('kitchen');
        expect(session()->has('kitchen_login_version'))->toBeFalse();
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
        $this->post('/kitchen/login', ['email' => 'other@hirutasu.example.jp', 'password' => 'password'])->assertRedirect('/kitchen');

        olcOperatorPost($this, $this->operator, "/ops/kitchens/{$this->kitchen->id}/owner-login/disable");

        $this->get('/kitchen')->assertOk();
        $this->assertAuthenticatedAs($otherOwner, 'kitchen');
    });
});

describe('CSRF', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');

        // テストの間は CSRF の検査が外れるので、外れない形に差し替える
        $this->app->instance(PreventRequestForgery::class, new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    });

    it('token の無い送信は 419 で断り、何も変えない', function (string $suffix): void {
        $disabled = $suffix === '/enable';

        if ($disabled) {
            kitchenDisable($this->owner);
        }

        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-login{$suffix}")->assertStatus(419);

        $this->owner->refresh();
        expect($this->owner->disabled_at !== null)->toBe($disabled)
            ->and($this->owner->login_version)->toBe(0)
            ->and(olcAudits())->toBe([]);
    })->with(['/disable', '/enable']);

    it('token が合えば通る', function (): void {
        $this->withSession(['_token' => 'test-token'])
            ->post("/ops/kitchens/{$this->kitchen->id}/owner-login/disable", ['_token' => 'test-token'])
            ->assertRedirect("/ops/kitchens/{$this->kitchen->id}");

        expect($this->owner->refresh()->disabled_at)->not->toBeNull();
    });
});
