<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * route の一覧を見るテスト（tests/Guard の RouteCoverageTest・CrossKitchenTest）で使う小さな関数。
 */
final class RouteList
{
    /**
     * 全部の route。
     *
     * @return list<Route>
     */
    public static function all(): array
    {
        return array_values(RouteFacade::getRoutes()->getRoutes());
    }

    /**
     * 名前の頭が prefix の route。
     *
     * @return list<Route>
     */
    public static function in(string $prefix): array
    {
        return array_values(array_filter(
            self::all(),
            fn (Route $route): bool => str_starts_with((string) $route->getName(), $prefix),
        ));
    }

    /** 落ちたときに出す route の見出し（例: GET|HEAD health public.health） */
    public static function label(Route $route): string
    {
        return implode('|', $route->methods()).' '.$route->uri().' '.($route->getName() ?? '(名前なし)');
    }

    /** route を叩く method（HEAD は GET と同じなので外す） */
    public static function method(Route $route): string
    {
        return array_values(array_diff($route->methods(), ['HEAD']))[0] ?? 'GET';
    }
}
