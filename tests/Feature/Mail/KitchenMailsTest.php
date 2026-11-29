<?php

declare(strict_types=1);

use App\Mail\Kitchen\AlreadyRegisteredMail;
use App\Mail\Kitchen\PasswordResetMail;
use App\Mail\Kitchen\SignupLinkMail;
use App\Mail\QueuedMailable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

uses(RefreshDatabase::class);

// 店のオーナーへのメール（登録のリンク・もう登録がある・再設定）。設計書 §11-4・§12-2。

const KITCHEN_MAIL_TO = 'owner@hirutasu.example.jp';
const KITCHEN_SIGNUP_URL = 'https://hirutasu.example.jp/kitchen/welcome?token=signup-token-abc';
const KITCHEN_LOGIN_URL = 'https://hirutasu.example.jp/kitchen/login';
const KITCHEN_FORGOT_URL = 'https://hirutasu.example.jp/kitchen/forgot';
const KITCHEN_RESET_URL = 'https://hirutasu.example.jp/kitchen/reset?token=reset-token-xyz&email=owner%40hirutasu.example.jp';

dataset('kitchen mails', [
    '登録のリンク' => [fn (): QueuedMailable => new SignupLinkMail(KITCHEN_SIGNUP_URL), [KITCHEN_SIGNUP_URL]],
    'もう登録がある' => [fn (): QueuedMailable => new AlreadyRegisteredMail(KITCHEN_LOGIN_URL, KITCHEN_FORGOT_URL), [KITCHEN_LOGIN_URL, KITCHEN_FORGOT_URL]],
    '再設定' => [fn (): QueuedMailable => new PasswordResetMail(KITCHEN_RESET_URL), [KITCHEN_RESET_URL]],
]);

it('キューに積まれ、すぐには送らない', function (Closure $make, array $urls): void {
    Mail::fake();

    $mail = $make();
    Mail::to(KITCHEN_MAIL_TO)->queue($mail);

    Mail::assertQueued($mail::class, fn (QueuedMailable $queued): bool => $queued->hasTo(KITCHEN_MAIL_TO));
    Mail::assertQueuedCount(1);
    Mail::assertNothingSent();
})->with('kitchen mails');

it('キューの表に、宛先とリンクを平文で積まない', function (Closure $make, array $urls): void {
    config(['queue.default' => 'database']);

    $mail = $make();
    expect($mail)->toBeInstanceOf(ShouldBeEncrypted::class);

    Mail::to(KITCHEN_MAIL_TO)->queue($mail);

    $payloads = DB::table('jobs')->pluck('payload');
    expect($payloads)->toHaveCount(1);

    $payload = (string) $payloads[0];
    expect($payload)->not->toContain(KITCHEN_MAIL_TO);
    foreach ($urls as $url) {
        expect($payload)->not->toContain($url);
    }

    // 暗号を解けば、中身はこのメール
    $command = json_decode($payload, true)['data']['command'];
    $job = unserialize(decrypt($command));
    expect($job)->toBeInstanceOf(SendQueuedMailable::class)
        ->and($job->mailable)->toBeInstanceOf($mail::class)
        ->and($job->mailable->hasTo(KITCHEN_MAIL_TO))->toBeTrue();
})->with('kitchen mails');

it('差出人は config の mail.from で、text だけで送り、本文に渡したリンクがそのまま 1 行で入る', function (Closure $make, array $urls): void {
    config(['mail.from.address' => 'noreply@hirutasu.example.jp']);

    Mail::to(KITCHEN_MAIL_TO)->sendNow($make());

    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(1);
    $email = $messages[0]->getOriginalMessage();
    assert($email instanceof Email);
    expect($email->getFrom()[0]->getAddress())->toBe('noreply@hirutasu.example.jp')
        ->and($email->getHtmlBody())->toBeNull();

    $lines = explode("\n", (string) $email->getTextBody());
    foreach ($urls as $url) {
        // & が &amp; にならず、リンクだけの行がある
        expect($lines)->toContain($url);
    }
})->with('kitchen mails');

it('件名は短い日本語で、本文は決まった文になる', function (): void {
    $signup = new SignupLinkMail(KITCHEN_SIGNUP_URL);
    $signup->assertHasSubject('【昼タス】登録の続き');
    $signup->assertSeeInText('期限は 24 時間です。');

    $already = new AlreadyRegisteredMail(KITCHEN_LOGIN_URL, KITCHEN_FORGOT_URL);
    $already->assertHasSubject('【昼タス】もう登録があります');
    $already->assertSeeInText('このメールはもう登録があります。');
    $already->assertSeeInText('パスワードを忘れたときは');

    $reset = new PasswordResetMail(KITCHEN_RESET_URL);
    $reset->assertHasSubject('【昼タス】パスワードの再設定');
    $reset->assertSeeInText('パスワードを決め直してください。');
});

it('もう登録があるメールは、ログインの次に再設定のリンクを並べる', function (): void {
    $text = (new AlreadyRegisteredMail(KITCHEN_LOGIN_URL, KITCHEN_FORGOT_URL))->render();

    expect(strpos($text, KITCHEN_LOGIN_URL))->toBeLessThan(strpos($text, KITCHEN_FORGOT_URL));
});
