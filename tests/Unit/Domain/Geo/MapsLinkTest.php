<?php

declare(strict_types=1);

use App\Domain\Geo\MapsLink;

it('県名を足した住所への車の道順の URL を返し、住所の県名は重ねない', function (string $address): void {
    $url = MapsLink::directions(20, $address);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith('https://www.google.com/maps/dir/?')
        ->and($query)->toBe(['api' => '1', 'destination' => '長野県木曽郡木曽町福島 1-1 A&B棟', 'travelmode' => 'driving']);
})->with([
    '県名なし' => ['木曽郡木曽町福島 1-1 A&B棟'],
    '県名あり' => ['長野県木曽郡木曽町福島 1-1 A&B棟'],
]);
