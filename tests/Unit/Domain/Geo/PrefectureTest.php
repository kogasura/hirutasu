<?php

declare(strict_types=1);

use App\Domain\Geo\Prefecture;

it('codes は 1 から 47 を順に返す', function (): void {
    expect(Prefecture::codes())->toBe(range(1, 47));
});

it('47 のコードはどれも名前を持ち、名前は重ならない', function (): void {
    $names = array_map(Prefecture::name(...), Prefecture::codes());

    expect($names)->toHaveCount(47)
        ->and(array_unique($names))->toHaveCount(47);
});

it('name は JIS のコードの名前を返す', function (int $code, string $name): void {
    expect(Prefecture::name($code))->toBe($name);
})->with([
    '北海道' => [1, '北海道'],
    '東京都' => [13, '東京都'],
    '京都府' => [26, '京都府'],
    '大阪府' => [27, '大阪府'],
    '沖縄県' => [47, '沖縄県'],
]);

it('name は表の外のコードを断る', function (int $code): void {
    expect(fn () => Prefecture::name($code))
        ->toThrow(InvalidArgumentException::class, '都道府県のコードは 1 から 47 です。');
})->with([
    '0' => [0],
    '48' => [48],
    '負' => [-1],
]);
