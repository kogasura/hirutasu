<?php

declare(strict_types=1);

use App\Support\Assets;

it('public/ の下のファイルに更新時刻を付ける', function (): void {
    expect(Assets::url('css/base.css'))->toBe('/css/base.css?v='.filemtime(public_path('css/base.css')));
});

it('public/ の外を指す形や URL は受けない', function (string $path): void {
    expect(fn () => Assets::url($path))->toThrow(InvalidArgumentException::class);
})->with([
    '上へ出る' => ['css/../../.env'],
    'URL' => ['https://cdn.example.com/x.js'],
]);
