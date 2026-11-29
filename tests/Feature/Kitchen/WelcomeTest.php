<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenSignup;
use App\Models\Operator;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

// 登録の続き・パスワードを決める（設計書 §11-4 の 5・6・9・§13-2）。

/** 長さの下限（12 字）ちょうどのパスワード */
const WELCOME_PASSWORD = 'abcdefghijkl';

/**
 * 登録の行を 1 つ作り、その token を返す。期限は作ってから 24 時間。
 */
function welcomeSignup(
    string $email = 'owner@example.jp',
    ?CarbonImmutable $expiresAt = null,
    ?CarbonImmutable $usedAt = null,
): string {
    $token = Tokens::generate();
    $expiresAt ??= CarbonImmutable::now('UTC')->addDay();

    $signup = new KitchenSignup;
    $signup->forceFill([
        'email' => $email,
        'token_hash' => app(Tokens::class)->hash($token),
        'consent_version' => '2026-12-01',
        'consent_at' => $expiresAt->subDay(),
        'expires_at' => $expiresAt,
        'used_at' => $usedAt,
        'created_at' => $expiresAt->subDay(),
    ]);
    $signup->save();

    return $token;
}

function welcomeSignupRow(string $email = 'owner@example.jp'): KitchenSignup
{
    return KitchenSignup::query()->where('email', $email)->firstOrFail();
}

/**
 * パスワードを決める POST。
 *
 * @param  array<string, string>  $extra
 */
function postWelcomePassword(TestCase $test, string $token, string $password = WELCOME_PASSWORD, ?string $confirmation = null, array $extra = []): TestResponse
{
    return $test->post('/kitchen/welcome/password', [
        'token' => $token,
        'password' => $password,
        'password_confirmation' => $confirmation ?? $password,
        ...$extra,
    ]);
}

/**
 * 断りの画面（一律の「このリンクは使えません」）であることを確かめる。
 */
function expectWelcomeRefused(TestResponse $response): void
{
    $response->assertOk()
        ->assertSee('このリンクは使えません')
        ->assertDontSee('name="token"', false)
        ->assertDontSee('name="password"', false);
}

/**
 * 行が何も増えていないことを確かめる（店・ログイン・監査）。
 */
function expectNothingOnboarded(int $kitchens = 0, int $accounts = 0): void
{
    expect(Kitchen::query()->count())->toBe($kitchens)
        ->and(KitchenAccount::query()->count())->toBe($accounts)
        ->and(AuditLog::query()->count())->toBe(0);
}

describe('GET /kitchen/welcome', function (): void {
    it('token を確かめずに「登録を続ける」のボタンだけを出し、行は変わらない', function (): void {
        $token = welcomeSignup();
        $before = welcomeSignupRow()->getAttributes();

        $this->get('/kitchen/welcome?token='.$token)
            ->assertOk()
            ->assertSee('登録を続ける')
            ->assertSee('action="'.route('public.kitchen.welcome.check').'"', false)
            ->assertSee('name="token" value="'.$token.'"', false)
            ->assertDontSee('name="password"', false);

        expect(welcomeSignupRow()->getAttributes())->toBe($before)
            ->and(welcomeSignupRow()->used_at)->toBeNull();
        expectNothingOnboarded();
    });

    it('使えない token でも、開いただけでは断らない（同じボタンを出す）', function (): void {
        $this->get('/kitchen/welcome?token=nope')
            ->assertOk()
            ->assertSee('name="token" value="nope"', false);

        $this->get('/kitchen/welcome')
            ->assertOk()
            ->assertSee('name="token" value=""', false);
    });

    it('token の字はそのまま出さず、エスケープする', function (): void {
        $this->get('/kitchen/welcome?token='.rawurlencode('"><b>x'))
            ->assertOk()
            ->assertDontSee('"><b>x', false)
            ->assertSee('value="&quot;&gt;&lt;b&gt;x"', false);
    });
});

describe('POST /kitchen/welcome（リンクを確かめる）', function (): void {
    it('使える token なら、パスワードの画面を出す。token はまだ使わない', function (): void {
        $token = welcomeSignup();

        $this->post('/kitchen/welcome', ['token' => $token])
            ->assertOk()
            ->assertSee('パスワードを決める')
            ->assertSee('action="'.route('public.kitchen.welcome.password').'"', false)
            ->assertSee('name="token" value="'.$token.'"', false)
            ->assertSee('name="password"', false)
            ->assertSee('name="password_confirmation"', false);

        expect(welcomeSignupRow()->used_at)->toBeNull();
        expectNothingOnboarded();
    });

    it('期限切れ・使用済み・でたらめ・空は、同じ断りの画面になる', function (): void {
        $now = CarbonImmutable::now('UTC');
        $expired = welcomeSignup('expired@example.jp', $now->subSecond());
        $used = welcomeSignup('used@example.jp', $now->addDay(), $now->subMinute());

        $contents = [];
        foreach (['期限切れ' => $expired, '使用済み' => $used, 'でたらめ' => Tokens::generate(), '空' => ''] as $case => $token) {
            $response = $this->post('/kitchen/welcome', ['token' => $token]);
            expectWelcomeRefused($response);
            $contents[$case] = (string) $response->getContent();
        }

        // 期限切れか使用済みかを出し分けない
        expect(array_unique($contents))->toHaveCount(1);
        expectNothingOnboarded();
    });

    it('期限ちょうどの token は使えない', function (): void {
        $now = CarbonImmutable::parse('2026-12-10 03:00:00.000000', 'UTC');
        CarbonImmutable::setTestNow($now);

        try {
            $token = welcomeSignup(expiresAt: $now);
            expectWelcomeRefused($this->post('/kitchen/welcome', ['token' => $token]));

            $justBefore = welcomeSignup('before@example.jp', $now->addMicrosecond());
            $this->post('/kitchen/welcome', ['token' => $justBefore])->assertOk()->assertSee('name="password"', false);
        } finally {
            CarbonImmutable::setTestNow();
        }
    });
});

describe('POST /kitchen/welcome/password（パスワードを決める）', function (): void {
    it('店（DRAFT）とログインを作り、used_at を立て、監査を 1 行書き、ログインして /kitchen/setup へ', function (): void {
        $token = welcomeSignup('owner@example.jp');
        $signup = welcomeSignupRow();

        postWelcomePassword($this, $token)->assertRedirect('/kitchen/setup');

        $kitchen = Kitchen::query()->sole();
        expect($kitchen->status)->toBe(KitchenStatus::Draft)
            ->and($kitchen->name)->toBe('')
            ->and($kitchen->notify_email)->toBe('owner@example.jp');

        $account = KitchenAccount::query()->sole();
        expect($account->kitchen_id)->toBe($kitchen->id)
            ->and($account->email)->toBe('owner@example.jp')
            ->and(Hash::check(WELCOME_PASSWORD, $account->password))->toBeTrue()
            ->and($account->consent_version)->toBe($signup->consent_version)
            ->and($account->consent_at->format('Y-m-d H:i:s.u'))->toBe($signup->consent_at->format('Y-m-d H:i:s.u'))
            ->and($account->disabled_at)->toBeNull();

        expect(welcomeSignupRow()->used_at)->not->toBeNull();

        $log = AuditLog::query()->sole();
        expect($log->actor_type)->toBe(ActorType::KitchenOwner)
            ->and($log->actor_id)->toBe($account->id)
            ->and($log->action)->toBe('kitchen.signed_up')
            ->and($log->target_type)->toBe('kitchen')
            ->and($log->target_id)->toBe((string) $kitchen->id)
            ->and($log->metadata)->toBeNull();

        expect(Auth::guard('kitchen')->id())->toBe($account->id);
        $this->assertAuthenticatedAs($account, 'kitchen');
    });

    it('ログインしたらセッションの id を作り直す', function (): void {
        $token = welcomeSignup();
        $cookie = config()->string('session.cookie');

        $first = $this->get('/kitchen/welcome?token='.$token)->assertOk();
        $before = (string) $first->getCookie($cookie)?->getValue();
        expect($before)->not->toBe('');

        // 同じセッションの cookie を持って決める
        $response = $this->withCookie($cookie, $before)
            ->post('/kitchen/welcome/password', [
                'token' => $token,
                'password' => WELCOME_PASSWORD,
                'password_confirmation' => WELCOME_PASSWORD,
            ])
            ->assertRedirect('/kitchen/setup');

        $after = (string) $response->getCookie($cookie)?->getValue();
        expect($after)->not->toBe('')
            ->and($after)->not->toBe($before);
    });

    it('同じ token でもう一度決めると断り、行は増えない', function (): void {
        $token = welcomeSignup();
        postWelcomePassword($this, $token)->assertRedirect('/kitchen/setup');
        Auth::guard('kitchen')->logout();

        expectWelcomeRefused(postWelcomePassword($this, $token, 'another-password-1'));
        expectWelcomeRefused($this->post('/kitchen/welcome', ['token' => $token]));

        expect(Kitchen::query()->count())->toBe(1)
            ->and(KitchenAccount::query()->count())->toBe(1)
            ->and(AuditLog::query()->count())->toBe(1);
        $this->assertGuest('kitchen');
    });

    it('期限切れ・でたらめの token は断り、行は増えずログインしない', function (string $case): void {
        $token = $case === 'expired'
            ? welcomeSignup(expiresAt: CarbonImmutable::now('UTC')->subSecond())
            : Tokens::generate();

        expectWelcomeRefused(postWelcomePassword($this, $token));

        expectNothingOnboarded();
        $this->assertGuest('kitchen');
    })->with(['期限切れ' => ['expired'], 'でたらめ' => ['random']]);

    it('同じメールのオーナーがもういれば断り、行は増えず、token は使わない', function (): void {
        $existing = KitchenAccount::factory()->create(['email' => 'owner@example.jp']);
        $token = welcomeSignup('owner@example.jp');

        expectWelcomeRefused(postWelcomePassword($this, $token));

        expectNothingOnboarded(kitchens: 1, accounts: 1);
        expect(KitchenAccount::query()->sole()->id)->toBe($existing->id)
            ->and(welcomeSignupRow()->used_at)->toBeNull();
        $this->assertGuest('kitchen');
    });

    it('同じメールの運営者がいれば断る（同じメールで 2 つのロールを作らない）', function (): void {
        Operator::factory()->create(['email' => 'owner@example.jp']);
        $token = welcomeSignup('owner@example.jp');

        expectWelcomeRefused(postWelcomePassword($this, $token));

        expectNothingOnboarded();
        expect(welcomeSignupRow()->used_at)->toBeNull();
    });

    it('同じメールのオーナーが同時にできたら（一意の索引に当たる）一律に断り、行は増えない', function (): void {
        $token = welcomeSignup('owner@example.jp');

        // 確かめた後・書く前に、別の要求が同じメールのオーナーを作った形にする
        $raced = false;
        KitchenAccount::creating(function (KitchenAccount $account) use (&$raced): void {
            if ($raced) {
                return;
            }
            $raced = true;
            KitchenAccount::factory()->create(['email' => $account->email]);
        });

        expectWelcomeRefused(postWelcomePassword($this, $token));

        expect($raced)->toBeTrue();
        // tx ごと戻るので、店も・割り込んだ行も・監査も残らない
        expectNothingOnboarded();
        expect(welcomeSignupRow()->used_at)->toBeNull();
        $this->assertGuest('kitchen');
    });

    it('パスワードが短い（11 字）と、同じ token のままパスワードの画面にエラーを出す', function (): void {
        $token = welcomeSignup();

        postWelcomePassword($this, $token, 'abcdefghijk')
            ->assertStatus(422)
            ->assertSee('パスワードを決める')
            ->assertSee('name="token" value="'.$token.'"', false)
            ->assertSee('＊短すぎます。12 文字以上にしてください')
            ->assertSee('aria-invalid="true"', false);

        expectNothingOnboarded();
        expect(welcomeSignupRow()->used_at)->toBeNull();
        $this->assertGuest('kitchen');
    });

    it('短くて確認も合わないときは、短さのエラーを出す', function (): void {
        $token = welcomeSignup();

        postWelcomePassword($this, $token, 'short', 'other')
            ->assertStatus(422)
            ->assertSee('＊短すぎます。12 文字以上にしてください')
            ->assertDontSee('＊2 つのパスワードが合いません');

        expectNothingOnboarded();
    });

    it('確認が合わないと、パスワードの画面にエラーを出す', function (): void {
        $token = welcomeSignup();

        postWelcomePassword($this, $token, WELCOME_PASSWORD, WELCOME_PASSWORD.'x')
            ->assertStatus(422)
            ->assertSee('name="token" value="'.$token.'"', false)
            ->assertSee('＊2 つのパスワードが合いません');

        expectNothingOnboarded();
        expect(welcomeSignupRow()->used_at)->toBeNull();
    });

    it('パスワードが無いと、パスワードの画面にエラーを出す', function (): void {
        $token = welcomeSignup();

        $this->post('/kitchen/welcome/password', ['token' => $token])
            ->assertStatus(422)
            ->assertSee('＊パスワードを入れてください');

        expectNothingOnboarded();
    });

    it('token が無いと、パスワードの画面ではなく断りの画面になる', function (): void {
        welcomeSignup();

        expectWelcomeRefused($this->post('/kitchen/welcome/password', [
            'password' => WELCOME_PASSWORD,
            'password_confirmation' => WELCOME_PASSWORD,
        ]));

        expectNothingOnboarded();
    });
});

describe('守り', function (): void {
    it('CSRF の token が無い POST は 419 で断り、行は変わらない', function (string $uri): void {
        $token = welcomeSignup();
        // テストの時は CSRF の検査が外れるので、local にして効かせる
        $this->app['env'] = 'local';

        $this->post($uri, [
            'token' => $token,
            'password' => WELCOME_PASSWORD,
            'password_confirmation' => WELCOME_PASSWORD,
        ])->assertStatus(419);

        expectNothingOnboarded();
        expect(welcomeSignupRow()->used_at)->toBeNull();
    })->with(['/kitchen/welcome', '/kitchen/welcome/password']);

    it('POST は password_ip で数え、上限を超えると 429', function (): void {
        config(['hirutasu.rate_limits.password_ip' => 2]);

        $this->post('/kitchen/welcome', ['token' => 'a'])->assertOk();
        $this->post('/kitchen/welcome/password', ['token' => 'b'])->assertStatus(422);
        $this->post('/kitchen/welcome', ['token' => 'c'])->assertStatus(429);

        // GET は password_ip で数えない
        $this->get('/kitchen/welcome?token=d')->assertOk();
    });
});
