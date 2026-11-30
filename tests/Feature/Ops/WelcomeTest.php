<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Http\Controllers\Ops\LinkPage;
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

    return ['operator' => $operator, ...opsLinkFromUrl($mail->inviteUrl)];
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

    opsLinkPost('/ops/welcome/check', $link)
        ->assertOk()
        ->assertSee('name="password"', false)
        ->assertSee('action="'.route('public.ops.welcome.store').'"', false)
        ->assertSee('value="'.$link['token'].'"', false);

    expect(DB::table('operator_invites')->count())->toBe(1)
        ->and($link['operator']->refresh()->password_set_at)->toBeNull();
});

it('だめな token・違うメール・再設定の表の token は、確かめで「使えません」を出す（:dataset）', function (Closure $tamper): void {
    $link = $tamper(opsInvite());

    opsLinkPost('/ops/welcome/check', $link)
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

    opsLinkPost('/ops/welcome', $link, ['password' => 'first-password'])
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

    opsLinkPost('/ops/welcome', $link, ['password' => 'first-password'])->assertRedirect(route('public.ops.login'));

    opsLinkPost('/ops/welcome', $link, ['password' => 'second-password'])
        ->assertRedirect(route('public.ops.welcome', ['token' => $link['token'], 'email' => $link['email']]))
        ->assertSessionHasErrors(['token' => LinkPage::INVALID]);

    expect(Hash::check('first-password', $link['operator']->refresh()->password))->toBeTrue()
        ->and(opsPasswordSetLogs())->toBe(1);

    opsLinkPost('/ops/welcome/check', $link)->assertOk()->assertSee('このリンクは使えません');
});

it('token が残っていても、もうパスワードを決めた人は決め直せない（同時に 2 回押したときの後の側）', function (): void {
    $link = opsInvite();
    // 先の側が決め終えた形（token を消す前に、後の側が確かめを通った）
    $link['operator']->forceFill(['password_set_at' => now()])->save();
    $before = $link['operator']->refresh()->password;

    // 確かめの画面も、パスワードの欄を出さずに断る
    opsLinkPost('/ops/welcome/check', $link)
        ->assertOk()
        ->assertSee('このリンクは使えません')
        ->assertDontSee('name="password"', false);

    opsLinkPost('/ops/welcome', $link, ['password' => 'second-password'])
        ->assertSessionHasErrors(['token' => LinkPage::INVALID]);

    expect($link['operator']->refresh()->password)->toBe($before)
        ->and(opsPasswordSetLogs())->toBe(0);
});

it('72 時間を過ぎた招待は、確かめも決めるのも断る', function (): void {
    $link = opsInvite();
    $this->travel(72 * 60 + 1)->minutes();

    opsLinkPost('/ops/welcome/check', $link)->assertOk()->assertSee('このリンクは使えません');

    opsLinkPost('/ops/welcome', $link, ['password' => 'first-password'])
        ->assertSessionHasErrors(['token' => LinkPage::INVALID]);

    expect($link['operator']->refresh()->password_set_at)->toBeNull()
        ->and(opsPasswordSetLogs())->toBe(0);
});

it('72 時間の内なら決められる', function (): void {
    $link = opsInvite();
    $this->travel(72 * 60 - 1)->minutes();

    opsLinkPost('/ops/welcome', $link, ['password' => 'first-password'])->assertRedirect(route('public.ops.login'));

    expect($link['operator']->refresh()->password_set_at)->not->toBeNull();
});

it('無いメールでは、パスワードのハッシュを作らずに断る', function (): void {
    $link = [...opsInvite(), 'email' => 'nobody@hirutasu.example.jp'];
    Hash::spy();

    opsLinkPost('/ops/welcome', $link, ['password' => 'first-password'])
        ->assertSessionHasErrors(['token' => LinkPage::INVALID]);

    Hash::shouldNotHaveReceived('make');
    expect(opsPasswordSetLogs())->toBe(0);
});

it('止めた人は、確かめも決めるのも断り、状態の列を書かない', function (): void {
    $link = opsInvite();
    $operator = $link['operator'];
    StateWrites::run(fn () => $operator->forceFill(['disabled_at' => CarbonImmutable::parse('2026-11-30 01:00:00', 'UTC')])->save());
    $before = $operator->refresh()->password;

    opsLinkPost('/ops/welcome/check', $link)->assertOk()->assertSee('このリンクは使えません');

    opsLinkPost('/ops/welcome', $link, ['password' => 'first-password'])
        ->assertSessionHasErrors(['token' => LinkPage::INVALID]);

    $row = $operator->refresh();
    expect($row->password_set_at)->toBeNull()
        ->and($row->password)->toBe($before)
        ->and($row->disabled_at?->toIso8601String())->toBe('2026-11-30T01:00:00+00:00')
        ->and(opsPasswordSetLogs())->toBe(0);
});

it('パスワードが短いと、token を残したままパスワードの欄に誤りを出す', function (): void {
    $link = opsInvite();

    // パスワードの欄は、確かめ（POST /ops/welcome/check）の返事の画面にある。
    // ブラウザはその URL を Referer に付けるが、戻り先はリンクを開いた画面
    $this->withHeader('Referer', url('/ops/welcome/check'));
    opsLinkPost('/ops/welcome', $link, ['password' => 'short'])
        ->assertRedirect(route('public.ops.welcome', ['token' => $link['token'], 'email' => $link['email']]));

    expect($link['operator']->refresh()->password_set_at)->toBeNull()
        ->and(DB::table('operator_invites')->count())->toBe(1)
        ->and(opsPasswordSetLogs())->toBe(0);

    // 戻った画面は、パスワードの欄と誤りの文
    $this->get($link['url'])
        ->assertOk()
        ->assertSee('name="password"', false)
        ->assertSee('短すぎます。12 文字以上にしてください。');
});

it('パスワードの長さは 12 文字から 72 バイトまで（bcrypt は 72 バイトより後ろを見ない）', function (string $password, ?string $error): void {
    $link = opsInvite();
    $before = $link['operator']->refresh()->password;

    $response = opsLinkPost('/ops/welcome', $link, ['password' => $password]);

    if ($error === null) {
        $response->assertRedirect(route('public.ops.login'))->assertSessionHasNoErrors();
        expect(Hash::check($password, $link['operator']->refresh()->password))->toBeTrue()
            ->and(opsPasswordSetLogs())->toBe(1);

        return;
    }

    $response->assertSessionHasErrors(['password' => $error]);
    expect($link['operator']->refresh()->password)->toBe($before)
        ->and($link['operator']->password_set_at)->toBeNull()
        ->and(DB::table('operator_invites')->count())->toBe(1)
        ->and(opsPasswordSetLogs())->toBe(0);
})->with([
    '半角 11 字' => [str_repeat('a', 11), '短すぎます。12 文字以上にしてください。'],
    '半角 12 字' => [str_repeat('a', 12), null],
    '半角 72 字' => [str_repeat('a', 72), null],
    '半角 73 字' => [str_repeat('a', 73), 'パスワードは 72 バイト以内にしてください'],
    '日本語 24 字（72 バイト）' => [str_repeat('あ', 24), null],
    '日本語 25 字（75 バイト）' => [str_repeat('あ', 25), 'パスワードは 72 バイト以内にしてください'],
    '日本語 30 字（90 バイト・字の数は 72 より少ない）' => [str_repeat('あ', 30), 'パスワードは 72 バイト以内にしてください'],
]);

it('監査を書けなければ、パスワードも token も元のまま', function (): void {
    $link = opsInvite();
    $before = $link['operator']->refresh()->password;

    AuditLog::creating(static function (): never {
        throw new RuntimeException('監査を書けませんでした。');
    });

    $this->withoutExceptionHandling();
    expect(fn () => opsLinkPost('/ops/welcome', $link, ['password' => 'first-password']))
        ->toThrow(RuntimeException::class, '監査を書けませんでした。');

    $row = $link['operator']->refresh();
    expect($row->password_set_at)->toBeNull()
        ->and($row->password)->toBe($before)
        ->and(DB::table('operator_invites')->count())->toBe(1);
});
