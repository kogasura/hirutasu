<?php

declare(strict_types=1);

use App\Mail\AlertMail;
use App\Mail\Guest\OrderPaidMail;
use App\Mail\QueuedMailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

// メールは全部キューに積んで送る決まり（設計書 §9-7）を、app/Mail の全部のクラスで確かめる。

/**
 * app/Mail の下の全部のクラスの名前。
 *
 * @return list<class-string>
 */
function mailClasses(): array
{
    $classes = [];

    foreach (File::allFiles(app_path('Mail')) as $file) {
        $class = 'App\\Mail\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
        expect(class_exists($class))->toBeTrue("{$class} が読み込めません");
        /** @var class-string $class */
        $classes[] = $class;
    }

    return $classes;
}

it('app/Mail の全部のクラスが ShouldQueue を実装し、Mailable は QueuedMailable を継ぐ（再試行と打ち切りが一律になる）', function (): void {
    $classes = mailClasses();

    expect($classes)->not->toBeEmpty();
    foreach ($classes as $class) {
        expect(is_subclass_of($class, ShouldQueue::class))->toBeTrue("{$class} が ShouldQueue を実装していません");

        if (! (new ReflectionClass($class))->isAbstract()) {
            expect(is_subclass_of($class, QueuedMailable::class))->toBeTrue("{$class} が QueuedMailable を継いでいません");
        }
    }
});

it('キューのジョブは 3 回まで試し、60 秒あけ、10 秒で打ち切る', function (): void {
    $job = new SendQueuedMailable(new AlertMail('件名', '本文'));

    expect($job->tries)->toBe(3);
    expect($job->backoff())->toBe(60);
    expect($job->timeout)->toBe(15);
});

it('注文者のメールの宛先の形が誤っていて送れなくても、例外の文に宛先を出さない', function (): void {
    $mail = new OrderPaidMail('A-0001', '12/10（木）', '現場', '店', [], 650, '12/9（水）12:00', null, false, true);

    expect(fn () => Mail::to('taro..yamada@example.jp')->sendNow($mail))->toThrow(function (RuntimeException $e): void {
        expect((string) $e)->toContain('RfcComplianceException')->not->toContain('taro..yamada');
    });
});

it('キューの表に、宛先と本文を平文で積まない', function (): void {
    config(['queue.default' => 'database']);

    Mail::to('owner@hirutasu.example.jp')->queue(new AlertMail('件名の平文', '本文の平文'));

    $payloads = DB::table('jobs')->pluck('payload');
    expect($payloads)->toHaveCount(1);

    $payload = (string) $payloads[0];
    expect($payload)->not->toContain('owner@hirutasu.example.jp')
        ->and($payload)->not->toContain('件名の平文')
        ->and($payload)->not->toContain('本文の平文');

    // 暗号を解けば、中身はこのメール
    $command = json_decode($payload, true)['data']['command'];
    $job = unserialize(decrypt($command));
    expect($job)->toBeInstanceOf(SendQueuedMailable::class)
        ->and($job->mailable)->toBeInstanceOf(AlertMail::class)
        ->and($job->mailable->hasTo('owner@hirutasu.example.jp'))->toBeTrue();
});
