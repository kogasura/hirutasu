<?php

declare(strict_types=1);

use App\Domain\Site\ReceiptCode;

it('使っていない記号を先から配り、1 文字を使い切ったら 2 文字にする', function (array $used, string $expected): void {
    expect(ReceiptCode::next($used))->toBe($expected);
})->with([
    'はじめ' => [[], 'A'],
    '抜けた所を埋める' => [['A', 'F'], 'C'],
    '1 文字を使い切った' => [str_split('ACFHKMRTXYDEGJLNPUVW'), 'AA'],
]);
