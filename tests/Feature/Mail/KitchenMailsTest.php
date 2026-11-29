<?php

declare(strict_types=1);

use App\Mail\Kitchen\AlreadyRegisteredMail;
use App\Mail\Kitchen\PasswordResetMail;
use App\Mail\Kitchen\SignupLinkMail;
use App\Mail\QueuedMailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

uses(RefreshDatabase::class);

// 店のオーナーへのメール（登録のリンク・もう登録がある・再設定）。設計書 §11-4・§12-2。
// 店と運営者の 6 つのメールに共通の決まり（キュー・暗号・差出人と text）も、ここで確かめる。dataset は tests/Datasets/AuthMails.php。

it('キューに積まれ、すぐには送らない', function (Closure $make, string $to, array $plain, array $links): void {
    Mail::fake();

    $mail = $make();
    Mail::to($to)->queue($mail);

    Mail::assertQueued($mail::class, fn (QueuedMailable $queued): bool => $queued->hasTo($to));
    Mail::assertQueuedCount(1);
    Mail::assertNothingSent();
})->with('auth mails');

it('キューの表に、宛先と中身を平文で積まない', function (Closure $make, string $to, array $plain, array $links): void {
    config(['queue.default' => 'database']);

    $mail = $make();
    Mail::to($to)->queue($mail);

    $payloads = DB::table('jobs')->pluck('payload');
    expect($payloads)->toHaveCount(1);

    $payload = (string) $payloads[0];
    expect($payload)->not->toContain($to);
    foreach ($plain as $secret) {
        // json の中で / は \/ に、日本語は \uXXXX になるので、両方の形で確かめる
        expect($payload)->not->toContain($secret)
            ->and($payload)->not->toContain(trim((string) json_encode($secret), '"'));
    }

    // 暗号を解けば、中身はこのメール
    $command = json_decode($payload, true)['data']['command'];
    $job = unserialize(decrypt($command));
    expect($job)->toBeInstanceOf(SendQueuedMailable::class)
        ->and($job->mailable)->toBeInstanceOf($mail::class)
        ->and($job->mailable->hasTo($to))->toBeTrue();
})->with('auth mails');

it('差出人は config の mail.from で、text だけで送り、本文に渡したリンクがそのまま 1 行で入る', function (Closure $make, string $to, array $plain, array $links): void {
    config(['mail.from.address' => 'noreply@hirutasu.example.jp']);

    Mail::to($to)->sendNow($make());

    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(1);
    $email = $messages[0]->getOriginalMessage();
    assert($email instanceof Email);
    expect($email->getFrom()[0]->getAddress())->toBe('noreply@hirutasu.example.jp')
        ->and($email->getHtmlBody())->toBeNull();

    $lines = explode("\n", (string) $email->getTextBody());
    foreach ($links as $url) {
        // & が &amp; にならず、リンクだけの行がある
        expect($lines)->toContain($url);
    }
})->with('auth mails');

it('件名は短い日本語で、本文は決まった文になる', function (): void {
    $signup = new SignupLinkMail(KITCHEN_SIGNUP_URL);
    $signup->assertHasSubject('【昼タス】登録の続き');
    $signup->assertSeeInText('期限は 24 時間です。');

    $already = new AlreadyRegisteredMail(KITCHEN_LOGIN_URL, KITCHEN_FORGOT_URL);
    $already->assertHasSubject('【昼タス】もう登録があります');
    $already->assertSeeInText('このメールはもう登録があります。');
    $already->assertSeeInText('パスワードを忘れたときは');

    // ログインの次に再設定のリンクを並べる
    $text = $already->render();
    $login = strpos($text, KITCHEN_LOGIN_URL);
    $forgot = strpos($text, KITCHEN_FORGOT_URL);
    expect($login)->toBeInt()
        ->and($forgot)->toBeInt()
        ->and($login)->toBeLessThan($forgot);

    $reset = new PasswordResetMail(KITCHEN_RESET_URL);
    $reset->assertHasSubject('【昼タス】パスワードの再設定');
    $reset->assertSeeInText('パスワードを決め直してください。');
});
