<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Text\JpText;
use App\Mail\Ops\InviteMail;
use App\Models\AuditLog;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Services\Ops\InvitationRefused;
use App\Services\Ops\OperatorInvitation;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;

uses(RefreshDatabase::class);

// 運営者の招待（設計書 §11-5 の 1・2・§4-2・§12-2）。

beforeEach(function (): void {
    Mail::fake();
});

/**
 * 積まれた招待のメールのリンクから、token と email を取り出す。
 *
 * @return array{url: string, token: string, email: string}
 */
function invitationLinkOf(InviteMail $mail): array
{
    $url = $mail->inviteUrl;
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    $token = $query['token'] ?? null;
    $email = $query['email'] ?? null;
    assert(is_string($token) && is_string($email));

    return ['url' => $url, 'token' => $token, 'email' => $email];
}

/**
 * 宛先に積まれた招待のメールを、積んだ順に返す。
 *
 * @return list<InviteMail>
 */
function queuedInvitesTo(string $email): array
{
    /** @var list<InviteMail> */
    return Mail::queued(InviteMail::class, fn (InviteMail $mail): bool => $mail->hasTo($email))->values()->all();
}

/**
 * 断られたときに、行も監査もメールも token も増えていないことを確かめる。
 */
function expectNothingInvited(int $operators): void
{
    expect(Operator::query()->count())->toBe($operators)
        ->and(AuditLog::query()->count())->toBe(0)
        ->and(DB::table('operator_invites')->count())->toBe(0);

    Mail::assertNothingQueued();
}

it('使えないパスワードで行を作り、password_set_at は null のまま', function (): void {
    $operator = app(OperatorInvitation::class)->invite('ops@hirutasu.example.jp', '運営 花子', null);

    $row = Operator::query()->findOrFail($operator->id);
    expect($row->email)->toBe('ops@hirutasu.example.jp')
        ->and($row->display_name)->toBe('運営 花子')
        ->and($row->password_set_at)->toBeNull()
        ->and($row->disabled_at)->toBeNull()
        // 平文ではなくハッシュで持ち、空や決まった字では入れない
        ->and(Hash::isHashed($row->password))->toBeTrue()
        ->and(Hash::check('password', $row->password))->toBeFalse();

    expect(auth('operator')->attempt(['email' => 'ops@hirutasu.example.jp', 'password' => '']))->toBeFalse();
});

it('監査に 1 行書く（コマンドからなら実行者は null・via は artisan・メールは書かない）', function (): void {
    $operator = app(OperatorInvitation::class)->invite('ops@hirutasu.example.jp', '運営 花子', null);

    $logs = AuditLog::query()->get();
    expect($logs)->toHaveCount(1);

    $log = $logs->firstOrFail();
    expect($log->actor_type)->toBe(ActorType::Operator)
        ->and($log->actor_id)->toBeNull()
        ->and($log->action)->toBe('operator.invited')
        ->and($log->target_type)->toBe('operator')
        ->and($log->target_id)->toBe((string) $operator->id)
        ->and($log->metadata)->toBe(['detail' => ['via' => 'artisan']]);
});

it('画面から招いたら、実行者は招いた人で via は screen', function (): void {
    $inviter = Operator::factory()->create();

    app(OperatorInvitation::class)->invite('second@hirutasu.example.jp', '運営 次郎', $inviter);

    $log = AuditLog::query()->sole();
    expect($log->actor_type)->toBe(ActorType::Operator)
        ->and($log->actor_id)->toBe($inviter->id)
        ->and($log->metadata)->toBe(['detail' => ['via' => 'screen']]);
});

it('招待のメールを宛先にキューで積み、リンクに token と email が入る', function (): void {
    app(OperatorInvitation::class)->invite('ops@hirutasu.example.jp', '運営 花子', null);

    Mail::assertQueuedCount(1);
    Mail::assertNothingSent();

    $mails = queuedInvitesTo('ops@hirutasu.example.jp');
    expect($mails)->toHaveCount(1);

    $link = invitationLinkOf($mails[0]);
    expect($link['url'])->toStartWith(url('/ops/welcome').'?')
        ->and($link['token'])->not->toBe('')
        ->and($link['email'])->toBe('ops@hirutasu.example.jp');
});

it('token は operator_invites にハッシュで入り、broker で使える', function (): void {
    $operator = app(OperatorInvitation::class)->invite('ops@hirutasu.example.jp', '運営 花子', null);
    $token = invitationLinkOf(queuedInvitesTo('ops@hirutasu.example.jp')[0])['token'];

    $rows = DB::table('operator_invites')->get();
    expect($rows)->toHaveCount(1);

    $stored = (string) $rows[0]->token;
    expect($rows[0]->email)->toBe('ops@hirutasu.example.jp')
        ->and($stored)->not->toBe($token)
        ->and(Hash::check($token, $stored))->toBeTrue();

    // 再設定の表には置かない
    expect(DB::table('operator_password_reset_tokens')->count())->toBe(0);

    /** @var PasswordBroker $broker */
    $broker = Password::broker('operator_invites');
    expect($broker->tokenExists($operator, $token))->toBeTrue();
});

it('メールは前後の空白を落とし、小文字にそろえて持つ', function (): void {
    app(OperatorInvitation::class)->invite("　 Ops@Hirutasu.Example.JP\t", '運営 花子', null);

    $row = Operator::query()->sole();
    expect($row->email)->toBe('ops@hirutasu.example.jp');

    expect(queuedInvitesTo('ops@hirutasu.example.jp'))->toHaveCount(1);
});

it('運営者かオーナーにあるメールは、大小や前後の空白が違っても断り、どちらに当たったかを文に出さない', function (string $owner, string $input): void {
    if ($owner === 'operator') {
        Operator::factory()->create(['email' => 'taken@hirutasu.example.jp']);
    } else {
        KitchenAccount::factory()->create(['email' => 'taken@hirutasu.example.jp']);
    }
    $before = Operator::query()->count();

    try {
        app(OperatorInvitation::class)->invite($input, '運営 花子', null);
        $this->fail('断られませんでした。');
    } catch (InvitationRefused $e) {
        expect($e)->toBeInstanceOf(DomainException::class)
            ->and($e->getMessage())->toBe('このメールは使えません。');
    }

    expectNothingInvited($before);
})->with([
    '運営者・同じ字' => ['operator', 'taken@hirutasu.example.jp'],
    '運営者・大文字と前後の空白' => ['operator', ' TAKEN@Hirutasu.Example.JP　'],
    'オーナー・同じ字' => ['kitchen', 'taken@hirutasu.example.jp'],
    'オーナー・大文字と前後の空白' => ['kitchen', "\tTaken@HIRUTASU.example.jp "],
]);

it('形の違うメールと ASCII でないメールを断る', function (string $input): void {
    expect(fn () => app(OperatorInvitation::class)->invite($input, '運営 花子', null))
        ->toThrow(InvalidArgumentException::class, 'メールの形が違います。');

    expectNothingInvited(0);
})->with([
    '空' => [''],
    '空白だけ' => ['　 '],
    '@ が無い' => ['ops.hirutasu.example.jp'],
    'ドメインが無い' => ['ops@'],
    '中に空白' => ['ops @hirutasu.example.jp'],
    '日本語の名前' => ['運営@hirutasu.example.jp'],
    '日本語のドメイン' => ['ops@昼タス.jp'],
    '全角の @' => ['ops＠hirutasu.example.jp'],
    // 254 字を超えるものは filter_var が断る（長さを別に見ていない）
    '255 字' => [str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 59).'.jp'],
]);

it('254 字のメールは受けて、そのまま持つ', function (): void {
    $email = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 58).'.jp';
    expect(strlen($email))->toBe(254);

    app(OperatorInvitation::class)->invite($email, '運営 花子', null);

    expect(Operator::query()->sole()->email)->toBe($email)
        ->and(queuedInvitesTo($email))->toHaveCount(1);
});

it('表示名は前後の空白を落として 1〜50 字だけ受ける', function (string $name, bool $accepted): void {
    $invite = fn () => app(OperatorInvitation::class)->invite('ops@hirutasu.example.jp', $name, null);

    if ($accepted) {
        $invite();
        expect(Operator::query()->sole()->display_name)->toBe(JpText::trim($name));

        return;
    }

    expect($invite)->toThrow(InvalidArgumentException::class, '表示名は 1〜50 字にしてください。');
    expectNothingInvited(0);
})->with([
    '空' => ['', false],
    '空白だけ' => ['　 ', false],
    '1 字' => ['運', true],
    '50 字' => [str_repeat('運', 50), true],
    '50 字と前後の空白' => [' '.str_repeat('運', 50).'　', true],
    '51 字' => [str_repeat('運', 51), false],
]);

it('tx の中で落ちたら、行も監査も token も残らず、メールも積まない', function (): void {
    // 監査の行を書くところで落とす（運営者の行は先に足してある）
    AuditLog::creating(static function (): never {
        throw new RuntimeException('監査を書けませんでした。');
    });

    expect(fn () => app(OperatorInvitation::class)->invite('ops@hirutasu.example.jp', '運営 花子', null))
        ->toThrow(RuntimeException::class, '監査を書けませんでした。');

    expectNothingInvited(0);
});

it('同じメールの招待が同時に走り、一意の制約に当たったら断る', function (): void {
    // 確かめた後・足す前に、別の招待が同じメールの行を足したことにする
    Operator::creating(static function (): void {
        DB::table('operators')->insert([
            'email' => 'race@hirutasu.example.jp',
            'password' => 'x',
            'display_name' => '運営 先',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        app(OperatorInvitation::class)->invite('race@hirutasu.example.jp', '運営 花子', null);
        $this->fail('断られませんでした。');
    } catch (InvitationRefused $e) {
        expect($e->getMessage())->toBe('このメールは使えません。')
            ->and($e->getPrevious())->toBeNull();
    }

    // 先に足した行も同じ tx の中なので、一緒に戻る
    expectNothingInvited(0);
});

it('resend はパスワードを決めていない人に token を作り直して送り、前のリンクは使えなくなる', function (): void {
    $service = app(OperatorInvitation::class);
    $operator = $service->invite('ops@hirutasu.example.jp', '運営 花子', null);
    $first = invitationLinkOf(queuedInvitesTo('ops@hirutasu.example.jp')[0])['token'];

    $this->travel(61)->seconds();
    $service->resend($operator, null);

    $mails = queuedInvitesTo('ops@hirutasu.example.jp');
    expect($mails)->toHaveCount(2);
    $second = invitationLinkOf($mails[1])['token'];

    /** @var PasswordBroker $broker */
    $broker = Password::broker('operator_invites');
    expect($second)->not->toBe($first)
        ->and($broker->tokenExists($operator, $second))->toBeTrue()
        ->and($broker->tokenExists($operator, $first))->toBeFalse()
        ->and(DB::table('operator_invites')->count())->toBe(1);

    // 行は作り直さない
    expect(Operator::query()->count())->toBe(1);
});

it('resend は監査に 1 行書く（実行者と via・メールは書かない）', function (?string $by): void {
    $operator = Operator::factory()->create(['password_set_at' => null]);
    $resentBy = $by === null ? null : Operator::factory()->create();

    app(OperatorInvitation::class)->resend($operator, $resentBy);

    $log = AuditLog::query()->sole();
    expect($log->actor_type)->toBe(ActorType::Operator)
        ->and($log->actor_id)->toBe($resentBy?->id)
        ->and($log->action)->toBe('operator.invite_resent')
        ->and($log->target_type)->toBe('operator')
        ->and($log->target_id)->toBe((string) $operator->id)
        ->and($log->metadata)->toBe(['detail' => ['via' => $by ?? 'artisan']]);

    expect(queuedInvitesTo($operator->email))->toHaveCount(1);
})->with([
    'コマンドから' => [null],
    '画面から' => ['screen'],
]);

it('resend は前に送ってから 60 秒の内なら断り、60 秒たてば送る', function (): void {
    $this->freezeTime();
    $service = app(OperatorInvitation::class);
    $operator = $service->invite('ops@hirutasu.example.jp', '運営 花子', null);
    $token = invitationLinkOf(queuedInvitesTo('ops@hirutasu.example.jp')[0])['token'];

    $this->travel(59)->seconds();

    try {
        $service->resend($operator, null);
        $this->fail('断られませんでした。');
    } catch (InvitationRefused $e) {
        expect($e->getMessage())->toBe('少し時間をおいてから送り直してください。');
    }

    // token も監査もメールも増えない
    /** @var PasswordBroker $broker */
    $broker = Password::broker('operator_invites');
    expect($broker->tokenExists($operator, $token))->toBeTrue()
        ->and(AuditLog::query()->pluck('action')->all())->toBe(['operator.invited']);
    Mail::assertQueuedCount(1);

    $this->travel(1)->seconds();
    $service->resend($operator, null);

    expect(AuditLog::query()->pluck('action')->all())->toBe(['operator.invited', 'operator.invite_resent'])
        ->and($broker->tokenExists($operator, $token))->toBeFalse();
    Mail::assertQueuedCount(2);
});

it('resend はパスワードを決めた人と止めた人には送らない', function (array $attributes, string $message): void {
    $operator = Operator::factory()->create($attributes);

    expect(fn () => app(OperatorInvitation::class)->resend($operator, null))
        ->toThrow(InvitationRefused::class, $message);

    expectNothingInvited(1);
})->with([
    'パスワードを決めた' => [[], 'この運営者はもうパスワードを決めています。'],
    '招待しただけで止めた' => [['password_set_at' => null, 'disabled_at' => now()], 'この運営者は止めてあります。'],
    'パスワードを決めて止めた' => [['disabled_at' => now()], 'この運営者は止めてあります。'],
]);

it('resend は手元の古い行でなく、DB の今の状態で確かめる', function (): void {
    $operator = Operator::factory()->create(['password_set_at' => null]);
    // 手元の行を引いた後に、別の操作が止めたことにする
    DB::table('operators')->where('id', $operator->id)->update(['disabled_at' => now()]);

    expect(fn () => app(OperatorInvitation::class)->resend($operator, null))
        ->toThrow(InvitationRefused::class, 'この運営者は止めてあります。');

    expectNothingInvited(1);
});

it('resend で監査を書けなければ、token を作り直さず、メールも積まない', function (): void {
    $this->freezeTime();
    $service = app(OperatorInvitation::class);
    $operator = $service->invite('ops@hirutasu.example.jp', '運営 花子', null);
    $token = invitationLinkOf(queuedInvitesTo('ops@hirutasu.example.jp')[0])['token'];
    $this->travel(61)->seconds();

    AuditLog::creating(static function (): never {
        throw new RuntimeException('監査を書けませんでした。');
    });

    expect(fn () => $service->resend($operator, null))
        ->toThrow(RuntimeException::class, '監査を書けませんでした。');

    /** @var PasswordBroker $broker */
    $broker = Password::broker('operator_invites');
    expect($broker->tokenExists($operator, $token))->toBeTrue()
        ->and(AuditLog::query()->count())->toBe(1);
    Mail::assertQueuedCount(1);
});
