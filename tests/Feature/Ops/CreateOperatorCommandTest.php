<?php

declare(strict_types=1);

use App\Mail\Ops\InviteMail;
use App\Models\AuditLog;
use App\Models\Operator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

// 最初の運営者を作るコマンド（設計書 §11-5 の 1）。

beforeEach(function (): void {
    Mail::fake();
});

it('artisan で最初の運営者を招待し、出力にリンクも token も出さない', function (): void {
    $code = Artisan::call('hirutasu:create-operator', [
        'email' => 'first@hirutasu.example.jp',
        '--name' => '運営 一郎',
    ]);
    $output = Artisan::output();

    expect($code)->toBe(0)
        ->and(trim($output))->toBe('招待のメールを積みました。');

    $operator = Operator::query()->sole();
    expect($operator->email)->toBe('first@hirutasu.example.jp')
        ->and($operator->display_name)->toBe('運営 一郎')
        ->and($operator->password_set_at)->toBeNull();

    $log = AuditLog::query()->sole();
    expect($log->action)->toBe('operator.invited')
        ->and($log->actor_id)->toBeNull()
        ->and($log->metadata)->toBe(['detail' => ['via' => 'artisan']]);

    $mails = Mail::queued(InviteMail::class, fn (InviteMail $mail): bool => $mail->hasTo('first@hirutasu.example.jp'));
    expect($mails)->toHaveCount(1);

    $url = $mails->firstOrFail()->inviteUrl;
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $token = $query['token'] ?? null;
    assert(is_string($token) && $token !== '');

    expect($output)->not->toContain($url)
        ->and($output)->not->toContain($token)
        ->and($output)->not->toContain('/ops/welcome')
        ->and($output)->not->toContain('http');
});

it('有効な運営者がいれば断り、行もメールも作らない', function (): void {
    Operator::factory()->create();

    $this->artisan('hirutasu:create-operator', ['email' => 'first@hirutasu.example.jp', '--name' => '運営 一郎'])
        ->expectsOutput('有効な運営者がもういます。2 人目からは画面で招待してください。')
        ->assertFailed();

    expect(Operator::query()->count())->toBe(1)
        ->and(AuditLog::query()->count())->toBe(0)
        ->and(DB::table('operator_invites')->count())->toBe(0);
    Mail::assertNothingQueued();
});

it('招待しただけの人（パスワードをまだ決めていない）しかいなければ作れる', function (): void {
    Operator::factory()->create(['password_set_at' => null]);

    $this->artisan('hirutasu:create-operator', ['email' => 'first@hirutasu.example.jp', '--name' => '運営 一郎'])
        ->expectsOutput('招待のメールを積みました。')
        ->assertSuccessful();

    expect(Operator::query()->where('email', 'first@hirutasu.example.jp')->exists())->toBeTrue();
    Mail::assertQueued(InviteMail::class, fn (InviteMail $mail): bool => $mail->hasTo('first@hirutasu.example.jp'));
});

it('--name が無ければ断る', function (): void {
    $this->artisan('hirutasu:create-operator', ['email' => 'first@hirutasu.example.jp'])
        ->expectsOutput('--name で表示名を渡してください。')
        ->assertFailed();

    expect(Operator::query()->count())->toBe(0);
    Mail::assertNothingQueued();
});

it('断られたときは理由だけを出し、メールを出力に出さない', function (array $args, string $message): void {
    Operator::factory()->create(['email' => 'taken@hirutasu.example.jp', 'password_set_at' => null]);

    $code = Artisan::call('hirutasu:create-operator', $args);
    $output = Artisan::output();

    expect($code)->toBe(1)
        ->and(trim($output))->toBe($message)
        ->and($output)->not->toContain('@');

    expect(Operator::query()->count())->toBe(1);
    Mail::assertNothingQueued();
})->with([
    '使われているメール' => [['email' => 'TAKEN@hirutasu.example.jp', '--name' => '運営 一郎'], 'このメールは使えません。'],
    '形の違うメール' => [['email' => 'not-an-email', '--name' => '運営 一郎'], 'メールの形が違います。'],
    '長すぎる表示名' => [['email' => 'first@hirutasu.example.jp', '--name' => str_repeat('運', 51)], '表示名は 1〜50 字にしてください。'],
]);
