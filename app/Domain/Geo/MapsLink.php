<?php

declare(strict_types=1);

namespace App\Domain\Geo;

/**
 * Google マップの道案内の URL（設計書 §12-4・H-07）。Maps URLs だけを使い、API キーは要らない。
 * 出発地は付けない（開いた時の、今いる場所から）。
 */
final class MapsLink
{
    /**
     * 1 か所への車の道順。県名は住所の頭に足す（住所が県名から始まっていれば足さない）。
     */
    public static function directions(int $prefecture, string $address): string
    {
        $name = Prefecture::name($prefecture);

        return 'https://www.google.com/maps/dir/?'.http_build_query([
            'api' => '1',
            'destination' => str_starts_with($address, $name) ? $address : $name.$address,
            'travelmode' => 'driving',
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
