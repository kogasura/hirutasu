<?php

declare(strict_types=1);

use App\Domain\Menu\DailyLimit;

// 品目ごとの 1 日の上限の残りと作業員の画面の札を、値だけで確かめる（設計書 D-65・§6-5・G-1）。アプリは起こさない。

it('その日の残りの数（:dataset）', function (?int $limit, int $counted, ?int $remaining): void {
    expect(DailyLimit::remaining($limit, $counted))->toBe($remaining);
})->with([
    '上限なし（NULL）は数えた数にかかわらず null' => [null, 500, null],
    '上限 0 は売り切れ' => [0, 0, 0],
    '数えた数が上限にちょうど届けば 0' => [10, 10, 0],
    '上限まで残りがあれば差' => [10, 7, 3],
    '上限を下げて数えた数が超えた日は 0（負にしない）' => [5, 8, 0],
]);

it('作業員の画面の札（:dataset）', function (?int $remaining, ?string $label): void {
    expect(DailyLimit::label($remaining))->toBe($label);
})->with([
    '上限なし（null）は出さない' => [null, null],
    '残り 6 は出さない' => [6, null],
    '残り 5（境）は残りの数' => [5, '残り 5 個'],
    '残り 0 は売り切れ' => [0, '売り切れ'],
]);
