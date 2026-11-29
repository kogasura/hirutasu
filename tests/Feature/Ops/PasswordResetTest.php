<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\LinkPage;
use App\Mail\Ops\PasswordResetMail;
use App\Models\Operator;
use App\Support\StateWrites;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// 運営者のパスワードの再設定（設計書 §11-5 の 4・§11-4 の 7）。broker は operators（60 分）。
// CSRF の検査（テストの中では本体が外す）は tests/Guard/RouteCoverageTest.php が route の一覧で見る。

beforeEach(function (): void {
    Mail::fake();
});

/**
 * 再設定の画面を開いてから、メールを送って再設定を頼む。
 */
function opsForgot(string $email): TestResponse
{
    test()->get('/ops/forgot')->assertOk();

    return test()->post('/ops/forgot', ['_token' => session()->token(), 'email' => $email]);
}

/**
 * 宛先に積まれた再設定のメールのリンクから、url・token・email を取り出す（1 通だけのとき）。
 *
 * @return array{url: string, token: string, email: string}
 */
function opsResetLinkTo(string $email): array
{
    $mails = Mail::queued(PasswordResetMail::class, fn (PasswordResetMail $mail): bool => $mail->hasTo($email))->values();
    expect($mails)->toHaveCount(1);

    /** @var PasswordResetMail $mail */
    $mail = $mails[0];

    return opsLinkFromUrl($mail->resetUrl);
}

it('再設定の画面は、メールの欄と送るボタンだけ', function (): void {
    $this->get('/ops/forgot')
        ->assertOk()
        ->assertSee('name="email"', false)
        ->assertSee('action="'.route('public.ops.forgot.store').'"', false)
        ->assertDontSee('name="password"', false);
});

it('返事はいつも同じで、メールはパスワードを決めた人だけに積む（:dataset）', function (Closure $arrange, string $email, bool $sent): void {
    $arrange();

    opsForgot($email)
        ->assertRedirect(route('public.ops.forgot'))
        ->assertSessionHasNoErrors();

    $this->get('/ops/forgot')
        ->assertOk()
        ->assertSee('メールを送りました')
        ->assertSee('メールのリンクを開いてください')
        ->assertDontSee('name="email"', false);

    if ($sent) {
        Mail::assertQueued(PasswordResetMail::class, 1);
        Mail::assertNothingSent();
        expect(DB::table('operator_password_reset_tokens')->count())->toBe(1);
    } else {
        Mail::assertNothingQueued();
        expect(DB::table('operator_password_reset_tokens')->count())->toBe(0);
    }

    // 再設定は招待の表に token を置かない
    expect(DB::table('operator_invites')->count())->toBe(0);
})->with([
    'パスワードを決めた人' => [fn () => Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']), 'ops@hirutasu.example.jp', true],
    '大小と前後の空白が違う' => [fn () => Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']), ' OPS@Hirutasu.Example.JP　', true],
    'メールが無い' => [fn () => Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']), 'nobody@hirutasu.example.jp', false],
    '招待しただけの人' => [fn () => Operator::factory()->create(['email' => 'ops@hirutasu.example.jp', 'password_set_at' => null]), 'ops@hirutasu.example.jp', false],
    '止めた人' => [fn () => Operator::factory()->create(['email' => 'ops@hirutasu.example.jp', 'disabled_at' => now()]), 'ops@hirutasu.example.jp', false],
]);

it('メールのリンクは /ops/reset?token=…&email=… で、token は表にハッシュで入る', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);

    opsForgot('ops@hirutasu.example.jp');

    $link = opsResetLinkTo('ops@hirutasu.example.jp');
    expect($link['url'])->toStartWith(url('/ops/reset').'?')
        ->and($link['email'])->toBe('ops@hirutasu.example.jp');

    $row = DB::table('operator_password_reset_tokens')->sole();
    expect($row->email)->toBe($operator->email)
        ->and($row->token)->not->toBe($link['token'])
        ->and(Hash::check($link['token'], (string) $row->token))->toBeTrue();
});

it('メールの形が違えば、送らずに欄に出す', function (): void {
    opsForgot('not-an-email')
        ->assertRedirect(route('public.ops.forgot'))
        ->assertSessionHasErrors(['email' => 'メールの形が違います。']);

    Mail::assertNothingQueued();
});

it('同じメールの再設定は 1 時間に上限の回数を超えると 429 で断る', function (): void {
    $limit = config()->integer('hirutasu.rate_limits.password_email');

    for ($i = 0; $i < $limit; $i++) {
        opsForgot('nobody@hirutasu.example.jp')->assertRedirect(route('public.ops.forgot'));
    }

    opsForgot('nobody@hirutasu.example.jp')->assertStatus(429);
});

it('リンクを開いた（GET）だけでは token を使わず、ボタンだけを出す', function (): void {
    Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    opsForgot('ops@hirutasu.example.jp');
    $link = opsResetLinkTo('ops@hirutasu.example.jp');

    $this->get($link['url'])
        ->assertOk()
        ->assertSee('action="'.route('public.ops.reset.check').'"', false)
        ->assertSee('value="'.$link['token'].'"', false)
        ->assertDontSee('name="password"', false);

    // 何度開いても token は残り、まだ使える
    $this->get($link['url'])->assertOk();
    expect(DB::table('operator_password_reset_tokens')->count())->toBe(1);

    opsLinkPost('/ops/reset/check', $link)
        ->assertOk()
        ->assertSee('name="password"', false)
        ->assertSee('action="'.route('public.ops.reset.store').'"', false);

    // 確かめても token は使わない
    expect(DB::table('operator_password_reset_tokens')->count())->toBe(1);
});

it('token と email の無いリンクは「使えません」を出す', function (string $query): void {
    $this->get('/ops/reset'.$query)
        ->assertOk()
        ->assertSee('このリンクは使えません')
        ->assertDontSee('name="token"', false);
})->with([
    '何も無い' => [''],
    'token だけ' => ['?token=abc'],
    'email だけ' => ['?email=ops%40hirutasu.example.jp'],
]);

it('だめな token・違うメールは、確かめのボタンで「使えません」を出す（:dataset）', function (Closure $tamper): void {
    Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    Operator::factory()->create(['email' => 'other@hirutasu.example.jp']);
    opsForgot('ops@hirutasu.example.jp');
    $link = $tamper(opsResetLinkTo('ops@hirutasu.example.jp'));

    opsLinkPost('/ops/reset/check', $link)
        ->assertOk()
        ->assertSee('このリンクは使えません')
        ->assertDontSee('name="password"', false);
})->with([
    '違う token' => [fn (array $link): array => [...$link, 'token' => str_repeat('0', 64)]],
    '別の人のメール' => [fn (array $link): array => [...$link, 'email' => 'other@hirutasu.example.jp']],
]);

it('token か email の欠けた確かめは、リンクの画面に戻して「使えません」を出す（:dataset）', function (string $missing): void {
    Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    opsForgot('ops@hirutasu.example.jp');
    $link = opsResetLinkTo('ops@hirutasu.example.jp');

    // 戻り先はリンクの画面。欠けた方は query に付けない
    opsLinkPost('/ops/reset/check', [...$link, $missing => ''])
        ->assertRedirect(route('public.ops.reset', array_diff_key(['token' => $link['token'], 'email' => $link['email']], [$missing => true])));

    $this->get($link['url'])
        ->assertOk()
        ->assertSee('このリンクは使えません')
        ->assertDontSee('name="password"', false);
})->with(['token', 'email']);

it('正しい token でパスワードを決め直し、token を消し、ログインさせずにログインの画面へ戻す', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    $setAt = $operator->password_set_at;
    opsForgot('ops@hirutasu.example.jp');
    $link = opsResetLinkTo('ops@hirutasu.example.jp');

    opsLinkPost('/ops/reset', $link, ['password' => 'new-password-1'])
        ->assertRedirect(route('public.ops.login'))
        ->assertSessionHas('notice.text', 'パスワードを決めました');

    $this->assertGuest('operator');

    $row = $operator->refresh();
    expect(Hash::check('new-password-1', $row->password))->toBeTrue()
        ->and(Hash::check('password', $row->password))->toBeFalse()
        ->and($row->password_set_at?->equalTo($setAt))->toBeTrue()
        ->and($row->disabled_at)->toBeNull()
        ->and(DB::table('operator_password_reset_tokens')->count())->toBe(0);

    // 知らせはログインの画面に出る
    $this->get('/ops/login')->assertOk()->assertSee('パスワードを決めました');

    // 新しいパスワードで入れる
    $this->post('/ops/login', [
        '_token' => session()->token(),
        'email' => 'ops@hirutasu.example.jp',
        'password' => 'new-password-1',
    ])->assertRedirect(url('/ops'));
    $this->assertAuthenticatedAs($operator, 'operator');
});

it('だめな token・使った token・期限の切れた token・止めた人では決め直せない（:dataset）', function (Closure $spoil): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    opsForgot('ops@hirutasu.example.jp');
    $link = $spoil(opsResetLinkTo('ops@hirutasu.example.jp'), $operator);
    $before = $operator->refresh()->password;

    opsLinkPost('/ops/reset', $link, ['password' => 'new-password-2'])
        ->assertRedirect(route('public.ops.reset', ['token' => $link['token'], 'email' => $link['email']]))
        ->assertSessionHasErrors(['token' => LinkPage::INVALID]);

    $this->assertGuest('operator');
    expect($operator->refresh()->password)->toBe($before);
})->with([
    '違う token' => [fn (array $link): array => [...$link, 'token' => str_repeat('0', 64)]],
    '1 回使った token' => [function (array $link): array {
        opsLinkPost('/ops/reset', $link, ['password' => 'new-password-1'])->assertRedirect(route('public.ops.login'));

        return $link;
    }],
    '60 分を過ぎた' => [function (array $link): array {
        test()->travel(61)->minutes();

        return $link;
    }],
    '送った後に止めた' => [function (array $link, Operator $operator): array {
        StateWrites::run(fn () => $operator->forceFill(['disabled_at' => now()])->save());

        return $link;
    }],
]);

it('再設定の token があっても、招待しただけの人は再設定で決められない', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp', 'password_set_at' => null]);
    $before = $operator->refresh()->password;

    /** @var PasswordBroker $broker */
    $broker = Password::broker('operators');
    $token = $broker->createToken($operator);
    $link = ['url' => route('public.ops.reset', ['token' => $token, 'email' => $operator->email]), 'token' => $token, 'email' => $operator->email];

    opsLinkPost('/ops/reset', $link, ['password' => 'new-password-1'])
        ->assertSessionHasErrors(['token' => LinkPage::INVALID]);

    $row = $operator->refresh();
    expect($row->password)->toBe($before)
        ->and($row->password_set_at)->toBeNull();
});

it('同じ token を同時に 2 回送ったとき、後の側は鍵を待つ間に token が消えていれば上書きしない', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    opsForgot('ops@hirutasu.example.jp');
    $link = opsResetLinkTo('ops@hirutasu.example.jp');
    $before = $operator->refresh()->password;

    // 運営者の行の鍵を取った直後に、先の側が使い終えて token を消した形にする
    DB::listen(static function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'from `operators`') && str_contains($query->sql, 'for update')) {
            DB::table('operator_password_reset_tokens')->delete();
        }
    });

    opsLinkPost('/ops/reset', $link, ['password' => 'new-password-2'])
        ->assertRedirect(route('public.ops.reset', ['token' => $link['token'], 'email' => $link['email']]))
        ->assertSessionHasErrors(['token' => LinkPage::INVALID]);

    expect($operator->refresh()->password)->toBe($before);
});

it('パスワードが短いと、token を残したままパスワードの欄に誤りを出す', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    opsForgot('ops@hirutasu.example.jp');
    $link = opsResetLinkTo('ops@hirutasu.example.jp');
    $before = $operator->refresh()->password;

    // パスワードの欄は、確かめ（POST /ops/reset/check）の返事の画面にある。
    // ブラウザはその URL を Referer に付けるが、戻り先はリンクを開いた画面
    $this->withHeader('Referer', url('/ops/reset/check'));
    opsLinkPost('/ops/reset', $link, ['password' => 'short'])
        ->assertRedirect(route('public.ops.reset', ['token' => $link['token'], 'email' => $link['email']]));

    expect($operator->refresh()->password)->toBe($before)
        ->and(DB::table('operator_password_reset_tokens')->count())->toBe(1);

    // 戻った画面は、パスワードの欄と誤りの文
    $this->get($link['url'])
        ->assertOk()
        ->assertSee('name="password"', false)
        ->assertSee('短すぎます。12 文字以上にしてください。');
});

it('再設定でも、72 バイトを超えるパスワードは字の数が少なくても断る', function (): void {
    $operator = Operator::factory()->create(['email' => 'ops@hirutasu.example.jp']);
    opsForgot('ops@hirutasu.example.jp');
    $link = opsResetLinkTo('ops@hirutasu.example.jp');
    $before = $operator->refresh()->password;

    opsLinkPost('/ops/reset', $link, ['password' => str_repeat('あ', 25)])
        ->assertSessionHasErrors(['password' => 'パスワードは 72 バイト以内にしてください']);

    expect($operator->refresh()->password)->toBe($before)
        ->and(DB::table('operator_password_reset_tokens')->count())->toBe(1);
});
