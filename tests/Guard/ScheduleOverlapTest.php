<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/*
| デプロイは、動いているタスクをスケジューラのロック（withoutOverlapping の mutex）で見る（設計書 §9-4 の 5・hirutasu:deploy-idle）。
| ロックを持たないタスクは、走っていても見えない。routes/console.php の全部のスケジュールが、
| withoutOverlapping を持ち、既定の名前（framework/schedule-<sha1>）のロックを使うことを確かめる。
*/

/**
 * @return list<Event>
 */
function scheduleOverlapEvents(): array
{
    return array_values(app(Schedule::class)->events());
}

it('スケジュールがある', function (): void {
    expect(scheduleOverlapEvents())->not->toBeEmpty();
});

it('全部のスケジュールが withoutOverlapping を持つ', function (): void {
    $without = array_map(
        fn (Event $event): string => (string) ($event->command ?? $event->description),
        array_values(array_filter(scheduleOverlapEvents(), fn (Event $event): bool => ! $event->withoutOverlapping)),
    );

    expect($without)->toBe([]);
});

it('全部のスケジュールが既定の名前のロックを使う（hirutasu:deploy-idle が数える頭で始まる）', function (): void {
    foreach (scheduleOverlapEvents() as $event) {
        expect($event->mutexNameResolver)->toBeNull()
            ->and($event->mutexName())->toStartWith('framework'.DIRECTORY_SEPARATOR.'schedule-');
    }
});
