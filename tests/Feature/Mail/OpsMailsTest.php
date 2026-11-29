<?php

declare(strict_types=1);

use App\Mail\Ops\InviteMail;
use App\Mail\Ops\KitchenStartedNoticeMail;
use App\Mail\Ops\PasswordResetMail;
use App\Mail\QueuedMailable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

uses(RefreshDatabase::class);

// 運営者へのメール（招待・再設定・店の登録の知らせ）。設計書 §11-5・§12-2・§6-1 O-8。

const OPS_MAIL_TO = 'operator@hirutasu.example.jp';
const OPS_INVITE_URL = 'https://hirutasu.example.jp/ops/welcome?token=invite-token-abc&email=operator%40hirutasu.example.jp';
const OPS_RESET_URL = 'https://hirutasu.example.jp/ops/reset?token=reset-token-xyz&email=operator%40hirutasu.example.jp';

dataset('ops mails', [
    '招待' => [fn (): QueuedMailable => new InviteMail(OPS_INVITE_URL), [OPS_INVITE_URL]],
    '再設定' => [fn (): QueuedMailable => new PasswordResetMail(OPS_RESET_URL), [OPS_RESET_URL]],
    '店の登録の知らせ' => [fn (): QueuedMailable => new KitchenStartedNoticeMail('ひるたす弁当', '2026-11-29 12:34', 42), ['ひるたす弁当']],
]);

it('キューに積まれ、すぐには送らない', function (Closure $make, array $secrets): void {
    Mail::fake();

    $mail = $make();
    Mail::to(OPS_MAIL_TO)->queue($mail);

    Mail::assertQueued($mail::class, fn (QueuedMailable $queued): bool => $queued->hasTo(OPS_MAIL_TO));
    Mail::assertQueuedCount(1);
    Mail::assertNothingSent();
})->with('ops mails');

it('キューの表に、宛先と中身を平文で積まない', function (Closure $make, array $secrets): void {
    config(['queue.default' => 'database']);

    $mail = $make();
    expect($mail)->toBeInstanceOf(ShouldBeEncrypted::class);

    Mail::to(OPS_MAIL_TO)->queue($mail);

    $payloads = DB::table('jobs')->pluck('payload');
    expect($payloads)->toHaveCount(1);

    $payload = (string) $payloads[0];
    expect($payload)->not->toContain(OPS_MAIL_TO);
    foreach ($secrets as $secret) {
        // json の中で日本語は \uXXXX になるので、両方の形で確かめる
        expect($payload)->not->toContain($secret)
            ->and($payload)->not->toContain(trim((string) json_encode($secret), '"'));
    }

    // 暗号を解けば、中身はこのメール
    $command = json_decode($payload, true)['data']['command'];
    $job = unserialize(decrypt($command));
    expect($job)->toBeInstanceOf(SendQueuedMailable::class)
        ->and($job->mailable)->toBeInstanceOf($mail::class)
        ->and($job->mailable->hasTo(OPS_MAIL_TO))->toBeTrue();
})->with('ops mails');

it('差出人は config の mail.from で、text だけで送る', function (Closure $make, array $secrets): void {
    config(['mail.from.address' => 'noreply@hirutasu.example.jp']);

    Mail::to(OPS_MAIL_TO)->sendNow($make());

    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(1);
    $email = $messages[0]->getOriginalMessage();
    assert($email instanceof Email);
    expect($email->getFrom()[0]->getAddress())->toBe('noreply@hirutasu.example.jp')
        ->and($email->getHtmlBody())->toBeNull()
        ->and((string) $email->getTextBody())->toContain($secrets[0]);
})->with('ops mails');

it('招待と再設定は、件名が短い日本語で、渡したリンクがそのまま 1 行で入る', function (): void {
    $invite = new InviteMail(OPS_INVITE_URL);
    $invite->assertHasSubject('【昼タス】運営者の招待');
    $invite->assertSeeInText('期限は 72 時間です。');
    expect(explode("\n", $invite->render()))->toContain(OPS_INVITE_URL);

    $reset = new PasswordResetMail(OPS_RESET_URL);
    $reset->assertHasSubject('【昼タス】運営者のパスワードの再設定');
    $reset->assertSeeInText('パスワードを決め直してください。');
    expect(explode("\n", $reset->render()))->toContain(OPS_RESET_URL);
});

it('店の登録の知らせは、店の名前・日時・id を載せる', function (): void {
    $mail = new KitchenStartedNoticeMail('ひるたす弁当 & 惣菜', '2026-11-29 12:34', 42);

    $mail->assertHasSubject('【昼タス】店の登録の知らせ');
    $mail->assertSeeInText('店の名前: ひるたす弁当 & 惣菜');
    $mail->assertSeeInText('日時: 2026-11-29 12:34');
    $mail->assertSeeInText('店の id: 42');
});

it('店の登録の知らせは、オーナーの PII を受け取る口を持たない', function (): void {
    $constructor = (new ReflectionClass(KitchenStartedNoticeMail::class))->getConstructor();
    expect($constructor)->not->toBeNull();
    assert($constructor !== null);

    $params = array_map(fn (ReflectionParameter $p): string => $p->getName(), $constructor->getParameters());
    expect($params)->toBe(['kitchenName', 'startedAtJst', 'kitchenId']);

    // 本文に渡る値（public な持ち物）も、この 3 つだけ
    $own = array_values(array_filter(
        (new ReflectionClass(KitchenStartedNoticeMail::class))->getProperties(ReflectionProperty::IS_PUBLIC),
        fn (ReflectionProperty $p): bool => $p->getDeclaringClass()->getName() === KitchenStartedNoticeMail::class,
    ));
    expect(array_map(fn (ReflectionProperty $p): string => $p->getName(), $own))
        ->toBe(['kitchenName', 'startedAtJst', 'kitchenId']);
});

it('店の登録の知らせの件名と本文に、メール・電話・氏名の字が無い', function (): void {
    $mail = new KitchenStartedNoticeMail('ひるたす弁当', '2026-11-29 12:34', 42);
    $mail->to(OPS_MAIL_TO);

    $text = $mail->render();
    $subject = (string) $mail->envelope()->subject;

    foreach ([$text, $subject] as $shown) {
        expect($shown)->not->toContain('@')
            ->and($shown)->not->toMatch('/0\d{1,4}-?\d{1,4}-?\d{3,4}/')
            ->and($shown)->not->toContain('氏名')
            ->and($shown)->not->toContain('電話')
            ->and($shown)->not->toContain('メール');
    }
});
