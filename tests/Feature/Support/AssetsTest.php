<?php

declare(strict_types=1);

use App\Support\Assets;

it('public/ の下のファイルに更新時刻を付ける', function (): void {
    expect(Assets::url('css/base.css'))->toBe('/css/base.css?v='.filemtime(public_path('css/base.css')));
});

it('ファイルが無ければ ?v= を付けない', function (): void {
    expect(Assets::url('css/no-such-file.css'))->toBe('/css/no-such-file.css');
});

it('public/ の外を指す形や URL は受けない', function (string $path): void {
    expect(fn () => Assets::url($path))->toThrow(InvalidArgumentException::class);
})->with([
    '空' => [''],
    '根からの形' => ['/css/base.css'],
    '上へ出る' => ['css/../../.env'],
    '上へ出る（先頭）' => ['../.env'],
    'URL' => ['https://cdn.example.com/x.js'],
    '二重の斜線' => ['css//base.css'],
    '問いの付いた形' => ['css/base.css?v=1'],
    '改行' => ["css/base.css\n"],
    '引用符' => ['css/base.css"onload="x'],
]);
