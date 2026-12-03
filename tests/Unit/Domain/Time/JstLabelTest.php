<?php

declare(strict_types=1);

use App\Domain\Time\JstLabel;

// 画面に出す JST の短い字を、値だけで確かめる。アプリも DB も起こさない。

it('JST の日付を「月/日（曜日）」にする（月と日の頭の 0 は付けない）', function (string $date, string $expected): void {
    expect(JstLabel::shortDate($date))->toBe($expected);
})->with([
    '木曜' => ['2026-12-03', '12/3（木）'],
    '日曜' => ['2026-12-06', '12/6（日）'],
    '1 月 1 日' => ['2027-01-01', '1/1（金）'],
]);

it('時刻を JST の「月/日（曜日）時:分」にする', function (string $utc, string $expected): void {
    expect(JstLabel::shortDateTime(new DateTimeImmutable($utc, new DateTimeZone('UTC'))))->toBe($expected);
})->with([
    'UTC 02:45（JST 11:45）' => ['2026-12-03 02:45:00', '12/3（木）11:45'],
    'UTC 14:59（JST 23:59）' => ['2026-12-03 14:59:59', '12/3（木）23:59'],
    'UTC 15:00（JST の次の日の 00:00）' => ['2026-12-03 15:00:00', '12/4（金）00:00'],
]);

it('今日から 1 日先は「明日」、2 日先は「あさって」、ほかは出さない', function (string $date, ?string $expected): void {
    expect(JstLabel::when('2026-12-03', $date))->toBe($expected);
})->with([
    '1 日先' => ['2026-12-04', '明日'],
    '2 日先' => ['2026-12-05', 'あさって'],
    '同じ日' => ['2026-12-03', null],
    '3 日先' => ['2026-12-06', null],
]);
