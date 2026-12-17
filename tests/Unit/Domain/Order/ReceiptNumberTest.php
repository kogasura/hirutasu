<?php

declare(strict_types=1);

use App\Domain\Order\ReceiptNumber;

it('記号と 4 桁の通し番号で出し、9999 の次は 0001 に戻す。記号が無い注文は日ごとの連番で出す', function (?string $code, ?int $seq, string $expected): void {
    expect(ReceiptNumber::format(7, $code, $seq))->toBe($expected);
})->with([
    ['A', 1, 'A-0001'],
    ['A', 9999, 'A-9999'],
    ['AA', 10000, 'AA-0001'],
    [null, null, 'No.0007'],
]);
