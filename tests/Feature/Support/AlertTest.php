<?php

declare(strict_types=1);

use App\Mail\AlertMail;
use App\Support\Alert;
use Illuminate\Database\QueryException;
use Illuminate\Mail\SentMessage;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

beforeEach(function (): void {
    config(['hirutasu.alert_email' => 'alert@hirutasu.example.jp']);
});

it('Alert::send は AlertMail を ALERT_EMAIL 宛てにキューに積む', function (): void {
    Mail::fake();

    Alert::send('心拍が止まりました', '最後の心拍: 2026-11-29 12:00');

    Mail::assertQueuedCount(1);
    Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('alert@hirutasu.example.jp')
        && $mail->alertSubject === '心拍が止まりました'
        && $mail->alertBody === '最後の心拍: 2026-11-29 12:00');
    Mail::assertNothingSent();
});

it('ALERT_EMAIL が :dataset なら、積まずに Log::critical に残す', function (?string $to): void {
    config(['hirutasu.alert_email' => $to]);
    Mail::fake();
    Log::spy();

    Alert::send('件名', '本文');

    Mail::assertNothingQueued();
    Mail::assertNothingSent();
    Log::shouldHaveReceived('critical')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'ALERT_EMAIL')
            && $context === ['subject' => '件名', 'body' => '本文']);
})->with([
    '無い' => [null],
    '空文字' => [''],
]);

it('キューに積むのが失敗しても、例外を外へ出さずに Log::critical に残す', function (): void {
    // キューの表が無い形で、DB に積めないときを作る。
    config([
        'queue.default' => 'database',
        'queue.connections.database.table' => 'no_such_jobs_table',
    ]);
    Log::spy();

    Alert::send('件名', '本文');

    Log::shouldHaveReceived('critical')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'キューに積めませんでした')
            && $context === ['subject' => '件名', 'body' => '本文', 'exception' => QueryException::class]);
});

it('キューを通して送ると、ALERT_EMAIL に件名と本文のメールが届く', function (): void {
    // テストのキューは sync・送り手は array。ジョブの直列化と text の組み立てを通す。
    Alert::send('送れなかった発注', "発注 id: 42\n店: 3 件 & 再送の待ち");

    /** @var list<SentMessage> $sent */
    $sent = app('mailer')->getSymfonyTransport()->messages()->all();

    expect($sent)->toHaveCount(1);
    $email = $sent[0]->getOriginalMessage();
    expect($email)->toBeInstanceOf(Email::class);
    /** @var Email $email */
    expect($email->getSubject())->toBe('送れなかった発注');
    expect($email->getTo()[0]->getAddress())->toBe('alert@hirutasu.example.jp');
    expect((string) $email->getTextBody())->toContain("発注 id: 42\n店: 3 件 & 再送の待ち");
    expect($email->getHtmlBody())->toBeNull();
});

it('ジョブが失敗したら Log::critical に残し、例外の文を書かず、アラートを積まない', function (): void {
    Mail::fake();
    Log::spy();
    $job = new SyncJob(app(), (string) json_encode([
        'uuid' => 'job-uuid-1',
        'displayName' => AlertMail::class,
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'data' => [],
    ]), 'sync', 'default');

    event(new JobFailed('database', $job, new RuntimeException('owner@example.jp に送れませんでした')));

    Mail::assertNothingQueued();
    Log::shouldHaveReceived('critical')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'ジョブが失敗しました')
            && $context === [
                'job' => AlertMail::class,
                'uuid' => 'job-uuid-1',
                'connection' => 'database',
                'exception' => RuntimeException::class,
            ]);
});

it('トランザクションの中で呼ばれたら、消えても残るように Log::critical にも書く', function (): void {
    config(['hirutasu.alert_email' => 'ops@hirutasu.web7.tokyo']);
    Mail::fake();
    Log::spy();

    DB::transaction(function (): void {
        Alert::send('件名', '本文');
    });

    Log::shouldHaveReceived('critical')
        ->withArgs(fn (string $message): bool => str_contains($message, 'トランザクションの中'))
        ->once();
    Mail::assertQueued(AlertMail::class);
});
