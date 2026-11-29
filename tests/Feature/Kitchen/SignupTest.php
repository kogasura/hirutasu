<?php

declare(strict_types=1);

use App\Jobs\ProcessKitchenSignup;
use App\Mail\Kitchen\AlreadyRegisteredMail;
use App\Mail\Kitchen\SignupLinkMail;
use App\Models\AuditLog;
use App\Models\KitchenAccount;
use App\Models\KitchenSignup;
use App\Models\Operator;
use App\Support\Crypto\Tokens;
use App\Support\RateLimits;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

// 店の登録の入口（設計書 §11-4 の 1〜4・§6-2 K-1・§13-2）。
// テストのキューは sync なので、Queue::fake しないときは、POST の中で ProcessKitchenSignup まで走る。

/** 同意の文の版（config/hirutasu.php）。文を変えて版を替えても、このテストは直さずに済む */
function signupTestVersion(): string
{
    return config()->string('hirutasu.consent.kitchen_version');
}

/**
 * 登録の画面から送る（CSRF の token は付けない。テストでは検査が外れる）。
 *
 * @param  array<string, mixed>  $input
 */
function signupTestPost(TestCase $test, array $input, string $ip = '127.0.0.1'): TestResponse
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])
        ->from('/kitchen/signup')
        ->post('/kitchen/signup', $input);
}

/**
 * 宛先に積まれた登録のリンクのメールを、積んだ順に返す。
 *
 * @return list<SignupLinkMail>
 */
function signupTestLinksTo(string $email): array
{
    /** @var list<SignupLinkMail> */
    return Mail::queued(SignupLinkMail::class, fn (SignupLinkMail $mail): bool => $mail->hasTo($email))->values()->all();
}

/** リンクの URL から token を取り出す */
function signupTestTokenOf(SignupLinkMail $mail): string
{
    parse_str((string) parse_url($mail->signupUrl, PHP_URL_QUERY), $query);
    $token = $query['token'] ?? null;
    assert(is_string($token));

    return $token;
}

/**
 * 返事の形（状態・行き先・入力の誤り）。どの枝でも同じかを比べる。
 *
 * @return array{status: int, location: string|null, errors: bool}
 */
function signupTestShape(TestResponse $response): array
{
    return [
        'status' => $response->getStatusCode(),
        'location' => $response->headers->get('Location'),
        'errors' => session()->has('errors'),
    ];
}

describe('画面', function (): void {
    it('登録の画面は、メールと同意のチェックと、同意の文へのリンクを出す', function (): void {
        $this->get('/kitchen/signup')
            ->assertOk()
            ->assertSee('お店の登録')
            ->assertSee('action="'.route('public.kitchen.signup.store').'"', false)
            ->assertSee('name="email"', false)
            ->assertSee('type="email"', false)
            ->assertSee('name="consent"', false)
            ->assertSee('type="checkbox"', false)
            ->assertSee('利用の取り決めとプライバシーに同意します')
            ->assertSee('href="'.route('public.kitchen.terms').'"', false)
            ->assertSee('name="_token"', false)
            ->assertSee('登録のメールを送る');
    });

    it('「メールを送りました」の画面は、いつも同じ文を出す', function (): void {
        $this->get('/kitchen/signup/sent')
            ->assertOk()
            ->assertSee('メールを送りました')
            ->assertSee('メールのリンクを開いてください')
            ->assertSee('href="'.route('public.kitchen.signup').'"', false);
    });

    it('同意の文の画面は、文の版を出す', function (): void {
        $this->get('/kitchen/terms')
            ->assertOk()
            ->assertSee('利用の取り決めとプライバシー')
            ->assertSee('Resend')
            ->assertSee(signupTestVersion());
    });

    it('同意の文の版は空でなく、consent_version の列の長さに収まる', function (string $table): void {
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'consent_version');
        assert(is_array($column) && is_string($column['type']));
        expect(preg_match('/\Avarchar\((\d+)\)\z/', $column['type'], $m))->toBe(1);

        expect(signupTestVersion())->not->toBe('')
            ->and(mb_strlen(signupTestVersion()))->toBeLessThanOrEqual((int) $m[1]);
    })->with(['kitchen_signups', 'kitchen_accounts']);
});

describe('入力', function (): void {
    beforeEach(function (): void {
        Queue::fake();
    });

    it('CSRF の token が無い POST は 419 で断り、積まない', function (): void {
        // テストでは CSRF の検査が外れるので、外さない形に替えて確かめる
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        $this->post('/kitchen/signup', ['email' => 'shop@example.jp', 'consent' => '1'])->assertStatus(419);

        Queue::assertNothingPushed();
    });

    it('同意のチェックが無いと断り、積まない', function (mixed $consent): void {
        $input = ['email' => 'shop@example.jp'];

        if ($consent !== null) {
            $input['consent'] = $consent;
        }

        signupTestPost($this, $input)
            ->assertRedirect('/kitchen/signup')
            ->assertSessionHasErrors(['consent' => '同意のチェックを入れてください'])
            ->assertSessionDoesntHaveErrors('email');

        Queue::assertNothingPushed();
    })->with([
        '無い' => [null],
        '空' => [''],
        '0' => ['0'],
        '違う字' => ['no'],
    ]);

    it('形の違うメールは断り、積まない', function (mixed $email, string $message): void {
        signupTestPost($this, ['email' => $email, 'consent' => '1'])
            ->assertRedirect('/kitchen/signup')
            ->assertSessionHasErrors(['email' => $message]);

        Queue::assertNothingPushed();
    })->with([
        '空' => ['', 'メールを入れてください'],
        '空白だけ' => ['　 ', 'メールを入れてください'],
        '@ のあとが無い' => ['ontake-bento@', 'メールの形が違います。@ のあとまで入れてください'],
        '@ が無い' => ['ontake-bento', 'メールの形が違います。@ のあとまで入れてください'],
        '配列' => [['a@example.jp'], 'メールの形が違います。@ のあとまで入れてください'],
        '255 字' => [str_repeat('a', 244).'@example.jp', 'メールは 254 字までにしてください'],
        'かな' => ['たろう@example.jp', 'メールは半角の英字・数字・記号で入れてください'],
        '全角の英字' => ['ｓｈｏｐ@example.jp', 'メールは半角の英字・数字・記号で入れてください'],
        '全角の @' => ['shop＠example.jp', 'メールは半角の英字・数字・記号で入れてください'],
        '日本語のドメイン' => ['shop@例え.jp', 'メールは半角の英字・数字・記号で入れてください'],
        '中の全角の空白' => ['sh　op@example.jp', 'メールは半角の英字・数字・記号で入れてください'],
    ]);

    it('254 字のメールは受ける', function (): void {
        $email = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 58).'.jp';
        expect(strlen($email))->toBe(254);

        signupTestPost($this, ['email' => $email, 'consent' => '1'])
            ->assertRedirect('/kitchen/signup/sent')
            ->assertSessionHasNoErrors();

        Queue::assertPushed(ProcessKitchenSignup::class, 1);
    });

    it('前後の空白を落として小文字にし、同意の版と時刻を付けて積む', function (): void {
        $now = $this->freezeSecond();

        signupTestPost($this, ['email' => "　 Shop@Example.JP\u{200B} ", 'consent' => 'on'])
            ->assertRedirect('/kitchen/signup/sent')
            ->assertSessionHasNoErrors();

        Queue::assertPushed(ProcessKitchenSignup::class, 1);
        Queue::assertPushed(ProcessKitchenSignup::class, fn (ProcessKitchenSignup $job): bool => $job->email === 'shop@example.jp'
            && $job->consentVersion === signupTestVersion()
            && $job->consentAt->equalTo($now));
    });

    it('一時の失敗で登録を落とさないよう、QueuedMailable と同じ回数と間で試し直す', function (): void {
        signupTestPost($this, ['email' => 'shop@example.jp', 'consent' => '1'])->assertRedirect('/kitchen/signup/sent');

        Queue::assertPushed(ProcessKitchenSignup::class, fn (ProcessKitchenSignup $job): bool => $job->tries === 3
            && $job->backoff === 60);
    });
});

describe('後の処理', function (): void {
    beforeEach(function (): void {
        Mail::fake();
    });

    it('キューの表には、メールを平文で残さない（暗号にして積む）', function (): void {
        config(['queue.default' => 'database']);

        signupTestPost($this, ['email' => 'secret-shop@example.jp', 'consent' => '1'])->assertRedirect('/kitchen/signup/sent');

        $payloads = DB::table('jobs')->pluck('payload')->all();
        expect($payloads)->toHaveCount(1);

        $payload = json_decode((string) $payloads[0], true, flags: JSON_THROW_ON_ERROR);
        expect($payload['displayName'])->toBe(ProcessKitchenSignup::class)
            ->and((string) $payloads[0])->not->toContain('secret-shop');
    });

    it('新しいメールは、token のハッシュ・同意・期限 24 時間の行を作り、リンクのメールを積む', function (): void {
        $now = $this->freezeSecond();

        signupTestPost($this, ['email' => 'new-shop@example.jp', 'consent' => '1'])
            ->assertRedirect('/kitchen/signup/sent')
            ->assertSessionHasNoErrors();

        $rows = KitchenSignup::query()->get();
        expect($rows)->toHaveCount(1);
        $row = $rows->firstOrFail();

        $links = signupTestLinksTo('new-shop@example.jp');
        expect($links)->toHaveCount(1);
        $token = signupTestTokenOf($links[0]);

        expect($row->email)->toBe('new-shop@example.jp')
            ->and($row->consent_version)->toBe(signupTestVersion())
            ->and($row->consent_at->equalTo($now))->toBeTrue()
            ->and($row->expires_at->equalTo($now->copy()->addHours(24)))->toBeTrue()
            ->and($row->used_at)->toBeNull()
            // DB に置くのはハッシュだけ
            ->and($row->token_hash)->toBe(app(Tokens::class)->hash($token))
            ->and(strlen($token))->toBe(32)
            ->and($links[0]->signupUrl)->toBe(url('/kitchen/welcome').'?token='.rawurlencode($token));

        Mail::assertNotQueued(AlreadyRegisteredMail::class);
        expect(AuditLog::query()->count())->toBe(0);
    });

    it('オーナーがもういるメールは、ログインと再設定の入口のメールを積み、行を作らない', function (): void {
        KitchenAccount::factory()->create(['email' => 'owner@example.jp']);

        signupTestPost($this, ['email' => 'Owner@Example.jp', 'consent' => '1'])
            ->assertRedirect('/kitchen/signup/sent')
            ->assertSessionHasNoErrors();

        Mail::assertQueued(AlreadyRegisteredMail::class, 1);
        Mail::assertQueued(AlreadyRegisteredMail::class, fn (AlreadyRegisteredMail $mail): bool => $mail->hasTo('owner@example.jp')
            && $mail->loginUrl === url('/kitchen/login')
            && $mail->forgotUrl === url('/kitchen/forgot'));
        Mail::assertNotQueued(SignupLinkMail::class);

        expect(KitchenSignup::query()->count())->toBe(0)
            ->and(AuditLog::query()->count())->toBe(0);
    });

    it('消したオーナーのメールは、もういるとみなさず、リンクを送る', function (): void {
        $gone = KitchenAccount::factory()->create(['email' => 'gone@example.jp']);
        StateWrites::run(fn () => $gone->delete());

        signupTestPost($this, ['email' => 'gone@example.jp', 'consent' => '1'])->assertRedirect('/kitchen/signup/sent');

        Mail::assertNotQueued(AlreadyRegisteredMail::class);
        expect(signupTestLinksTo('gone@example.jp'))->toHaveCount(1)
            ->and(KitchenSignup::query()->count())->toBe(1);
    });

    it('運営者のメールは、何も積まず、行も作らない', function (): void {
        Operator::factory()->create(['email' => 'ops@example.jp']);

        signupTestPost($this, ['email' => 'OPS@example.jp', 'consent' => '1'])
            ->assertRedirect('/kitchen/signup/sent')
            ->assertSessionHasNoErrors();

        Mail::assertNothingQueued();
        expect(KitchenSignup::query()->count())->toBe(0)
            ->and(AuditLog::query()->count())->toBe(0);
    });

    it('3 つの枝で、返事と行き先が同じ', function (): void {
        KitchenAccount::factory()->create(['email' => 'owner@example.jp']);
        Operator::factory()->create(['email' => 'ops@example.jp']);

        $shapes = [];

        foreach (['new-shop@example.jp', 'owner@example.jp', 'ops@example.jp'] as $email) {
            $shapes[$email] = signupTestShape(signupTestPost($this, ['email' => $email, 'consent' => '1']));
        }

        expect(array_values(array_unique($shapes, SORT_REGULAR)))->toBe([[
            'status' => 302,
            'location' => url('/kitchen/signup/sent'),
            'errors' => false,
        ]]);
    });

    it('同じメールで 2 回送ると、前の使っていない行の期限を今にし、新しい行とリンクを作る', function (): void {
        $first = CarbonImmutable::parse('2026-12-10 01:00:00', 'UTC');
        $second = $first->addMinutes(10);

        // 使った行とほかのメールの行は、そのまま残す
        $used = new KitchenSignup;
        $used->forceFill([
            'email' => 'twice@example.jp',
            'token_hash' => str_repeat('a', 64),
            'consent_version' => signupTestVersion(),
            'consent_at' => $first->subHour(),
            'expires_at' => $first->addHours(23),
            'used_at' => $first->subMinutes(30),
            'created_at' => $first->subHour(),
        ])->save();

        $this->travelTo($first);
        signupTestPost($this, ['email' => 'other@example.jp', 'consent' => '1'])->assertRedirect('/kitchen/signup/sent');
        signupTestPost($this, ['email' => 'twice@example.jp', 'consent' => '1'])->assertRedirect('/kitchen/signup/sent');

        $this->travelTo($second);
        signupTestPost($this, ['email' => 'twice@example.jp', 'consent' => '1'])->assertRedirect('/kitchen/signup/sent');

        $links = signupTestLinksTo('twice@example.jp');
        expect($links)->toHaveCount(2);
        [$oldToken, $newToken] = [signupTestTokenOf($links[0]), signupTestTokenOf($links[1])];
        expect($oldToken)->not->toBe($newToken);

        $byHash = fn (string $token): KitchenSignup => KitchenSignup::query()
            ->where('token_hash', app(Tokens::class)->hash($token))
            ->firstOrFail();

        expect($byHash($oldToken)->expires_at->equalTo($second))->toBeTrue()
            ->and($byHash($newToken)->expires_at->equalTo($second->addHours(24)))->toBeTrue()
            ->and($byHash($newToken)->consent_at->equalTo($second))->toBeTrue()
            ->and($used->refresh()->expires_at->equalTo($first->addHours(23)))->toBeTrue()
            ->and(KitchenSignup::query()->where('email', 'other@example.jp')->firstOrFail()->expires_at->equalTo($first->addHours(24)))->toBeTrue()
            ->and(KitchenSignup::query()->count())->toBe(4);
    });
});

describe('レート制限', function (): void {
    beforeEach(function (): void {
        Queue::fake();
    });

    it('signup_email を超えても同じ返事のまま、積まない', function (): void {
        $limit = 3;
        config(['hirutasu.rate_limits.signup_email' => $limit]);
        $response = null;

        // 大文字や前後の空白が違っても、同じメールとして数える
        $spellings = ['same@example.jp', 'SAME@example.jp', ' same@example.jp '];

        for ($i = 0; $i < $limit; $i++) {
            $response = signupTestPost($this, ['email' => $spellings[$i % count($spellings)], 'consent' => '1'], '10.0.0.'.($i + 1));
            $response->assertRedirect('/kitchen/signup/sent');
        }

        Queue::assertPushed(ProcessKitchenSignup::class, $limit);

        // 上限の次（IP を替えても）は、同じ返事のまま積まない
        $over = signupTestPost($this, ['email' => 'Same@Example.jp', 'consent' => '1'], '10.0.1.1');
        assert($response instanceof TestResponse);
        expect(signupTestShape($over))->toBe(signupTestShape($response));
        Queue::assertPushed(ProcessKitchenSignup::class, $limit);

        // ほかのメールは数えが別
        signupTestPost($this, ['email' => 'other@example.jp', 'consent' => '1'], '10.0.1.1')->assertRedirect('/kitchen/signup/sent');
        Queue::assertPushed(ProcessKitchenSignup::class, $limit + 1);

        // 1 時間たてば、また積む
        $this->travel(1)->hours();
        signupTestPost($this, ['email' => 'same@example.jp', 'consent' => '1'], '10.0.1.1')->assertRedirect('/kitchen/signup/sent');
        Queue::assertPushed(ProcessKitchenSignup::class, $limit + 2);
    });

    it('signup_ip を超えると 429 の画面を出し、積まない', function (): void {
        config(['hirutasu.rate_limits.signup_ip' => 2]);

        signupTestPost($this, ['email' => 'a@example.jp', 'consent' => '1'], '10.0.0.1')->assertRedirect('/kitchen/signup/sent');
        signupTestPost($this, ['email' => 'b@example.jp', 'consent' => '1'], '10.0.0.1')->assertRedirect('/kitchen/signup/sent');
        signupTestPost($this, ['email' => 'c@example.jp', 'consent' => '1'], '10.0.0.1')
            ->assertStatus(429)
            ->assertSee('回数が多すぎます');

        Queue::assertPushed(ProcessKitchenSignup::class, 2);

        // ほかの IP は数えが別
        signupTestPost($this, ['email' => 'c@example.jp', 'consent' => '1'], '10.0.0.2')->assertRedirect('/kitchen/signup/sent');
        Queue::assertPushed(ProcessKitchenSignup::class, 3);
    });

    it('signup_global を超えると、IP を替えても 429 の画面を出し、積まない', function (): void {
        config(['hirutasu.rate_limits.signup_global' => 2]);

        signupTestPost($this, ['email' => 'a@example.jp', 'consent' => '1'], '10.0.0.1')->assertRedirect('/kitchen/signup/sent');
        signupTestPost($this, ['email' => 'b@example.jp', 'consent' => '1'], '10.0.0.2')->assertRedirect('/kitchen/signup/sent');
        signupTestPost($this, ['email' => 'c@example.jp', 'consent' => '1'], '10.0.0.3')
            ->assertStatus(429)
            ->assertSee('回数が多すぎます');

        Queue::assertPushed(ProcessKitchenSignup::class, 2);
    });

    it('signup_email を数えられない（cache が落ちた）ときは 503 で断り、積まない', function (): void {
        Exceptions::fake();

        // signup_email の数えのキーだけ、読むと落ちる cache（signup_ip・signup_global の middleware は通す）
        $store = new class extends ArrayStore
        {
            public function get($key): mixed
            {
                if (is_string($key) && str_starts_with($key, 'signup_email:')) {
                    throw new RuntimeException('テストのための cache の失敗です。');
                }

                return parent::get($key);
            }
        };
        Cache::extend('signup_flaky', fn () => Cache::repository($store));
        config([
            'cache.stores.signup_flaky' => ['driver' => 'signup_flaky'],
            'cache.limiter' => 'signup_flaky',
        ]);
        app()->forgetInstance(Illuminate\Cache\RateLimiter::class);
        RateLimiter::clearResolvedInstance(Illuminate\Cache\RateLimiter::class);
        RateLimits::define();

        signupTestPost($this, ['email' => 'shop@example.jp', 'consent' => '1'])->assertStatus(503);

        Queue::assertNothingPushed();
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'テストのための cache の失敗です。');
    });
});
