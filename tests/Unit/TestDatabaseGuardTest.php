<?php

declare(strict_types=1);

use Tests\TestCase;

// 判定の関数だけを確かめる。アプリも DB も起こさない（本物の DB に触らない）。

it('DB 名が _test で終われば止めない', function (string $database): void {
    expect(fn () => TestCase::ensureTestDatabase($database))->not->toThrow(RuntimeException::class);
})->with([
    'hirutasu_test',
    'x_test',
]);

it('DB 名が _test で終わらなければ例外で止める', function (mixed $database): void {
    expect(fn () => TestCase::ensureTestDatabase($database))
        ->toThrow(RuntimeException::class, 'テストの DB 名が _test で終わっていません');
})->with([
    '手元の DB' => 'hirutasu',
    '途中に _test がある' => 'hirutasu_test_old',
    '大文字' => 'hirutasu_TEST',
    '末尾が test だけ' => 'hirutasutest',
    '空' => '',
    'SQLite のメモリ' => ':memory:',
    '未設定' => null,
]);
