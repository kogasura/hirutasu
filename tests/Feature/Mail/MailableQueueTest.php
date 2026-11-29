<?php

declare(strict_types=1);

use App\Mail\AlertMail;
use App\Mail\QueuedMailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\File;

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

it('app/Mail の全部のクラスが ShouldQueue を実装する', function (): void {
    $classes = mailClasses();

    expect($classes)->not->toBeEmpty();
    foreach ($classes as $class) {
        expect(is_subclass_of($class, ShouldQueue::class))->toBeTrue("{$class} が ShouldQueue を実装していません");
    }
});

it('app/Mail の全部の Mailable が QueuedMailable を継ぐ（再試行と打ち切りが一律になる）', function (): void {
    $concrete = array_filter(mailClasses(), fn (string $class): bool => ! (new ReflectionClass($class))->isAbstract());

    expect($concrete)->not->toBeEmpty();
    foreach ($concrete as $class) {
        expect(is_subclass_of($class, QueuedMailable::class))->toBeTrue("{$class} が QueuedMailable を継いでいません");
    }
});

it('キューのジョブは 3 回まで試し、60 秒あけ、10 秒で打ち切る', function (): void {
    $job = new SendQueuedMailable(new AlertMail('件名', '本文'));

    expect($job->tries)->toBe(3);
    expect($job->backoff())->toBe(60);
    expect($job->timeout)->toBe(10);
});
