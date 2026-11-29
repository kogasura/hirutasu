<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Http\Requests\Ops\LinkCheckRequest;
use App\Mail\Ops\InviteMail;
use App\Models\AuditLog;
use App\Models\Operator;
use App\Services\Ops\OperatorInvitation;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// 招待を受けて、運営者がパスワードを決める（設計書 §11-5 の 3・§11-4 の 5）。broker は operator_invites（72 時間）。
// CSRF の検査（テストの中では本体が外す）は tests/Guard/RouteCoverageTest.php が route の一覧で見る。

beforeEach(function (): void {
    Mail::fake();
});

/**
 * OperatorInvitation::invite で招き、積まれた招待のメールのリンクを返す。
 *
 * @return array{operator: Operator, url: string, token: string, email: string}
 */
function opsInvite(string $email = 'ops@hirutasu.example.jp'): array
{
    $operator = app(OperatorInvitation::class)->invite($email, '運営 花子', null);

    $mails = Mail::queued(InviteMail::class, fn (InviteMail $mail): bool => $mail->hasTo($email))->values();
    expect($mails)->toHaveCount(1);

    /** @var InviteMail $mail */
    $mail = $mails[0];
    parse_str((string) parse_url($mail->inviteUrl, PHP_URL_QUERY), $query);
    $token = $query['token'] ?? null;
    $address = $query['email'] ?? null;
    assert(is_string($token) && is_string($address));

    return ['operator' => $operator, 'url' => $mail->inviteUrl, 'token' => $token, 'email' => $address];
}

/**
 * リンクを開いて（GET）から、token と email を POST する。
 *
 * @param  array{url: string, token: string, email: string}  $link
 * @param  array<string, string>  $extra
 */
function opsWelcomePost(string $path, array $link, array $extra = []): TestResponse
{
    test()->get($link['url'])->assertOk();

    return test()->post($path, [
        '_token' => session()->token(),
        'token' => $link['token'],
        'email' => $link['email'],
        ...$extra,
    ]);
}

/** パスワードを決めたときの監査の行の数 */
function opsPasswordSetLogs(): int
{
    return AuditLog::query()->where('action', 'operator.password_set')->count();
}

it('リンクを開いた（GET）だけでは token を使わず、ボタンだけを出す', function (): void {
    $link = opsInvite();

    $this->get($link['url'])
        ->assertOk()
        ->assertSee('action="'.route('public.ops.welcome.check').'"', false)
        ->assertSee('value="'.$link['token'].'"', false)
        ->assertDontSee('name="password"', false);

    // 何度開いても token は残る
    $this->get($link['url'])->assertOk();
    expect(DB::table('operator_invites')->count())->toBe(1)
        ->and($link['operator']->refresh()->password_set_at)->toBeNull();
});

it('ボタン（POST）で token を確かめ、パスワードの欄を出す。確かめても token は使わない', function (): void {
    $link = opsInvite();

    opsWelcomePost('/ops/welcome/check', $link)
        ->assertOk()
        ->assertSee('name="password"', false)
        ->assertSee('action="'.route('public.ops.welcome.store').'"', false)
        ->assertSee('value="'.$link['token'].'"', false);

    expect(DB::table('operator_invites')->count())->toBe(1)
        ->and($link['operator']->refresh()->password_set_at)->toBeNull();
});

it('だめな token・違うメール・再設定の表の token は、確かめで「使えません」を出す（:dataset）', function (Closure $tamper): void {
    $link = $tamper(opsInvite());

    opsWelcomePost('/ops/welcome/check', $link)
        ->assertOk()
        ->assertSee('このリンクは使えません')
        ->assertDontSee('name="password"', false);
})->with([
    '違う token' => [fn (array $link): array => [...$link, 'token' => str_repeat('0', 64)]],
    '別の人のメール' => [function (array $link): array {
        Operator::factory()->create(['email' => 'other@hirutasu.example.jp', 'password_set_at' => null]);

        return [...$link, 'email' => 'other@hirutasu.example.jp'];
    }],
    '再設定の broker の token' => [function (array $link): array {
        /** @var PasswordBroker $broker */
        $broker = Password::broker('operators');

        return [...$link, 'token' => $broker->createToken($link['operator'])];
    }],
]);

it('パスワードを決めると password_set_at が立ち、監査に 1 行書き、ログインさせずにログインの画面へ戻す', function (): void {
    $link = opsInvite();
    $operator = $link['operator'];
    $this->freezeTime();

    opsWelcomePost('/ops/welcome', $link, ['password' => 'first-password'])
        ->assertRedirect(route('public.ops.login'))
        ->assertSessionHas('notice.text', 'パスワードを決めました');

    $this->assertGuest('operator');

    $row = $operator->refresh();
    expect($row->password_set_at?->equalTo(CarbonImmutable::now('UTC')))->toBeTrue()
        ->and(Hash::check('first-password', $row->password))->toBeTrue()
        ->and($row->disabled_at)->toBeNull()
        ->and(DB::table('operator_invites')->count())->toBe(0);

    // 招待の 1 行と、パスワードを決めた 1 行
    $log = AuditLog::query()->where('action', 'operator.password_set')->sole();
    expect($log->actor_type)->toBe(ActorType::Operator)
        ->and($log->actor_id)->toBe($operator->id)
        ->and($log->target_type)->toBe('operator')
        ->and($log->target_id)->toBe((string) $operator->id)
        ->and($log->metadata)->toBeNull();

    // 決めたパスワードで入れる
    $this->get('/ops/login')->assertOk()->assertSee('パスワードを決めました');
    $this->post('/ops/login', [
        '_token' => session()->token(),
        'email' => 'ops@hirutasu.example.jp',
        'password' => 'first-password',
    ])->assertRedirect(url('/ops'));
    $this->assertAuthenticatedAs($operator, 'operator');
});

it('同じ token は 2 回使えない', function (): void {
    $link = opsInvite();

    opsWelcomePost('/ops/welcome', $link, ['password' => 'first-password'])->assertRedirect(route('public.ops.login'));

    opsWelcomePost('/ops/welcome', $link, ['password' => 'second-password'])
        ->assertRedirect(route('public.ops.welcome', ['token' => $link['token'], 'email' => $link['email']]))
        ->assertSessionHasErrors(['token' => LinkCheckRequest::INVALID]);

    expect(Hash::check('first-password', $link['operator']->refresh()->password))->toBeTrue()
        ->and(opsPasswordSetLogs())->toBe(1);

    opsWelcomePost('/ops/welcome/check', $link)->assertOk()->assertSee('このリンクは使えません');
});

it('token が残っていても、もうパスワードを決めた人は決め直せない（同時に 2 回押したときの後の側）', function (): void {
    $link = opsInvite();
    // 先の側が決め終えた形（token を消す前に、後の側が確かめを通った）
    $link['operator']->forceFill(['password_set_at' => now()])->save();
    $before = $link['operator']->refresh()->password;

    opsWelcomePost('/ops/welcome', $link, ['password' => 'second-password'])
        ->assertSessionHasErrors(['token' => LinkCheckRequest::INVALID]);

    expect($link['operator']->refresh()->password)->toBe($before)
        ->and(opsPasswordSetLogs())->toBe(0);
});

it('72 時間を過ぎた招待は、確かめも決めるのも断る', function (): void {
    $link = opsInvite();
    $this->travel(72 * 60 + 1)->minutes();

    opsWelcomePost('/ops/welcome/check', $link)->assertOk()->assertSee('このリンクは使えません');

    opsWelcomePost('/ops/welcome', $link, ['password' => 'first-password'])
        ->assertSessionHasErrors(['token' => LinkCheckRequest::INVALID]);

    expect($link['operator']->refresh()->password_set_at)->toBeNull()
        ->and(opsPasswordSetLogs())->toBe(0);
});

it('72 時間の内なら決められる', function (): void {
    $link = opsInvite();
    $this->travel(72 * 60 - 1)->minutes();

    opsWelcomePost('/ops/welcome', $link, ['password' => 'first-password'])->assertRedirect(route('public.ops.login'));

    expect($link['operator']->refresh()->password_set_at)->not->toBeNull();
});

it('止めた人は、確かめも決めるのも断り、状態の列を書かない', function (): void {
    $link = opsInvite();
    $operator = $link['operator'];
    StateWrites::run(fn () => $operator->forceFill(['disabled_at' => CarbonImmutable::parse('2026-11-30 01:00:00', 'UTC')])->save());
    $before = $operator->refresh()->password;

    opsWelcomePost('/ops/welcome/check', $link)->assertOk()->assertSee('このリンクは使えません');

    opsWelcomePost('/ops/welcome', $link, ['password' => 'first-password'])
        ->assertSessionHasErrors(['token' => LinkCheckRequest::INVALID]);

    $row = $operator->refresh();
    expect($row->password_set_at)->toBeNull()
        ->and($row->password)->toBe($before)
        ->and($row->disabled_at?->toIso8601String())->toBe('2026-11-30T01:00:00+00:00')
        ->and(opsPasswordSetLogs())->toBe(0);
});

it('パスワードが短いと、token を残したままパスワードの欄に誤りを出す', function (): void {
    $link = opsInvite();

    // 戻り先はリンクを開いた画面（前の GET）
    opsWelcomePost('/ops/welcome', $link, ['password' => 'short'])
        ->assertRedirectContains('/ops/welcome?');

    expect($link['operator']->refresh()->password_set_at)->toBeNull()
        ->and(DB::table('operator_invites')->count())->toBe(1)
        ->and(opsPasswordSetLogs())->toBe(0);

    // 戻った画面は、パスワードの欄と誤りの文
    $this->get($link['url'])
        ->assertOk()
        ->assertSee('name="password"', false)
        ->assertSee('短すぎます。8 文字以上にしてください。');
});

it('監査を書けなければ、パスワードも token も元のまま', function (): void {
    $link = opsInvite();
    $before = $link['operator']->refresh()->password;

    AuditLog::creating(static function (): never {
        throw new RuntimeException('監査を書けませんでした。');
    });

    $this->withoutExceptionHandling();
    expect(fn () => opsWelcomePost('/ops/welcome', $link, ['password' => 'first-password']))
        ->toThrow(RuntimeException::class, '監査を書けませんでした。');

    $row = $link['operator']->refresh();
    expect($row->password_set_at)->toBeNull()
        ->and($row->password)->toBe($before)
        ->and(DB::table('operator_invites')->count())->toBe(1);
});
