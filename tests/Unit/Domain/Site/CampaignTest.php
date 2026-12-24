<?php

declare(strict_types=1);

use App\Domain\Site\Campaign;

it('出すと決めた現場だけ帯の字を返し、終わりの日はその日まで出す（値段は書かない）', function (bool $on, ?string $endsOn, ?array $expected): void {
    expect(Campaign::banner($on, $endsOn, '2027-01-31'))->toBe($expected);
})->with([
    '出さない現場' => [false, '2027-02-28', null],
    '終わりの日なし' => [true, null, ['text' => 'ただいまキャンペーン価格です', 'until' => null]],
    '終わりの日の当日' => [true, '2027-01-31', ['text' => 'ただいまキャンペーン価格です', 'until' => '（1月31日まで）']],
    '終わりの日の次の日' => [true, '2027-01-30', null],
]);
