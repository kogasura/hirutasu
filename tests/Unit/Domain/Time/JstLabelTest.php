<?php

declare(strict_types=1);

use App\Domain\Time\JstLabel;

// 画面に出す JST の短い字を、値だけで確かめる。アプリも DB も起こさない。

it('JST の日付を「月/日（曜日）」にする（月と日の頭の 0 は付けない）', function (string $date, string $expected): void {
    expect(JstLabel::shortDate($date))->toBe($expected);
})->with([
    '1 月 1 日' => ['2027-01-01', '1/1（金）'],
]);

it('時刻を JST の「月/日（曜日）時:分」にする', function (string $utc, string $expected): void {
    expect(JstLabel::shortDateTime(new DateTimeImmutable($utc, new DateTimeZone('UTC'))))->toBe($expected);
})->with([
    'UTC 15:00（JST の次の日の 00:00）' => ['2026-12-03 15:00:00', '12/4（金）00:00'],
]);

it('今日から 1 日先は「明日」、2 日先は「あさって」、ほかは出さない', function (string $date, ?string $expected): void {
    expect(JstLabel::when('2026-12-03', $date))->toBe($expected);
})->with([
    '2 日先' => ['2026-12-05', 'あさって'],
    '3 日先' => ['2026-12-06', null],
]);
