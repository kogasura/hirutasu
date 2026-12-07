<?php

declare(strict_types=1);

use App\Domain\Menu\DailyLimit;

// 品目ごとの 1 日の上限の残りを、値だけで確かめる（設計書 D-65・§6-5）。アプリは起こさない。

it('その日の残りの数（:dataset）', function (?int $limit, int $counted, ?int $remaining): void {
    expect(DailyLimit::remaining($limit, $counted))->toBe($remaining);
})->with([
    '上限なし（NULL）は数えた数にかかわらず null' => [null, 500, null],
    '上限 0 は売り切れ' => [0, 0, 0],
    '数えた数が上限にちょうど届けば 0' => [10, 10, 0],
    '上限まで残りがあれば差' => [10, 7, 3],
    '上限を下げて数えた数が超えた日は 0（負にしない）' => [5, 8, 0],
]);
