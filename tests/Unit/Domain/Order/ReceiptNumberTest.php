<?php

declare(strict_types=1);

use App\Domain\Order\ReceiptNumber;

it('受取番号を 4 桁にそろえ、4 桁を超えたら切らない', function (int $receiptNo, string $expected): void {
    expect(ReceiptNumber::format($receiptNo))->toBe($expected);
})->with([
    [1, '0001'],
    [9999, '9999'],
    [10000, '10000'],
]);
