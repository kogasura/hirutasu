<?php

declare(strict_types=1);

use App\Domain\Site\OrderAvailability;

// 運営の画面の「注文」の列の字（admin-design S-12）。値だけで確かめる。アプリも DB も起こさない。

it('QR・現場・店の状態から字を決める（:dataset）', function (bool $qrActive, bool $siteActive, bool $kitchenListed, string $expected): void {
    expect(OrderAvailability::label($qrActive, $siteActive, $kitchenListed))->toBe($expected);
})->with([
    '3 つがそろう' => [true, true, true, '可'],
    '店だけが掲載中でない' => [true, true, false, '不可（店が停止）'],
    '現場と店が止まっている（現場が先）' => [true, false, false, '不可（現場が停止）'],
    '3 つとも止まっている（QR が先）' => [false, false, false, '不可（QR が停止）'],
]);
