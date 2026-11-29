<?php

declare(strict_types=1);

use App\Http\Middleware\SetKitchenContext;
use App\Models\KitchenAccount;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\AuthenticateWithBasicAuth;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Tests\Support\RouteList;

uses(RefreshDatabase::class);

/*
| route の網羅の検査（設計書 §11-1）。Route::getRoutes() の一覧から作る。
| 1. 全部の route に名前があり、組の頭（public.・kitchen.・ops.）のどれかで始まる。
| 2. 組ごとのログインの middleware（kitchen.* は auth:kitchen と kitchen.context・ops.* は auth:operator・public.* はログインを見ない）。
| 3. 公開の route の一覧は tests/Guard/PublicRoutes/*.php を合わせた物と同じ（数を固定する）。
| 4. kitchen.* の入力（route の引数と FormRequest の規則）に店の id が無い。
|    規則は、本物の要求に近い形（route の引数・ログインのオーナー・店の文脈）で作る。DB はオーナーを作るのに使う。
| 5. GET・HEAD 以外は全部 CSRF の検査（PreventRequestForgery）を通る。
*/

/** 組の名前の頭 */
const ROUTE_COVERAGE_GROUPS = ['public.', 'kitchen.', 'ops.'];

/** CSRF の検査を外してよい route の名前。外すのは Stripe の Webhook だけ（M3 で public.stripe.webhook を足す）。 */
const ROUTE_COVERAGE_CSRF_EXEMPT = [];

/**
 * route に効く middleware（別名と組を解き、外した物を除いた後）。
 *
 * @return list<string>
 */
function routeCoverageMiddleware(Route $route): array
{
    $resolved = app(Router::class)->gatherRouteMiddleware($route);

    return array_values(array_filter($resolved, is_string(...)));
}

/** middleware の文字列（例: Authenticate:kitchen）のクラスの名前 */
function routeCoverageMiddlewareClass(string $middleware): string
{
    return explode(':', $middleware, 2)[0];
}

/** 店の id を指す名前か（kitchen・kitchen_id・kitchenId など。大文字と _ を見ない） */
function routeCoverageIsKitchenKey(string $name, bool $allowBare = false): bool
{
    $normalized = strtolower(str_replace(['_', '-'], '', $name));

    return $normalized === 'kitchenid' || (! $allowBare && $normalized === 'kitchen');
}

/**
 * FormRequest の規則（rules()）。本物の要求に近い形を作って、コンテナで呼ぶ。
 * route の写しを要求に結ぶ（URI の {item} がそのまま引数の値になる）。ログインのオーナーと店の文脈も張る。
 *
 * @param  class-string<FormRequest>  $class
 * @return array<array-key, mixed>
 */
function routeCoverageRules(Route $route, string $class, KitchenAccount $account): array
{
    $request = $class::createFrom(Request::create('/'.ltrim($route->uri(), '/'), RouteList::method($route)));

    // 共有の route を書き換えないように、写しを結ぶ。形の決まり（where）で結べなかった引数には仮の値を入れる
    $bound = (clone $route)->bind($request);

    foreach ($route->parameterNames() as $name) {
        if (! $bound->hasParameter($name)) {
            $bound->setParameter($name, '{'.$name.'}');
        }
    }

    $request->setContainer(app());
    $request->setRouteResolver(fn (): Route => $bound);
    $request->setUserResolver(fn (): KitchenAccount => $account);

    if (! method_exists($request, 'rules')) {
        return [];
    }

    app(KitchenContext::class)->set($account);

    try {
        $rules = app()->call([$request, 'rules']);
    } finally {
        app()->forgetInstance(KitchenContext::class);
    }

    return is_array($rules) ? $rules : [];
}

beforeEach(function (): void {
    // 別名と組（web・auth など）は HTTP の Kernel を作るときに router へ渡る。要求を送る前でも解けるように先に作る
    app(HttpKernel::class);
});

it('全部の route に名前があり、組の頭（public.・kitchen.・ops.）のどれかで始まる', function (): void {
    $outside = [];

    foreach (RouteList::all() as $route) {
        $name = (string) $route->getName();
        // 組の頭だけ（例: public.）は、組のファイルで名前を付け忘れた route
        $groups = array_filter(
            ROUTE_COVERAGE_GROUPS,
            fn (string $prefix): bool => str_starts_with($name, $prefix) && $name !== $prefix,
        );

        if (count($groups) !== 1) {
            $outside[] = RouteList::label($route);
        }
    }

    expect($outside)->toBe([]);
});

it('組ごとにログインの middleware が付く。公開の組はログインを見ない', function (): void {
    $missing = [];

    foreach (RouteList::all() as $route) {
        $middleware = routeCoverageMiddleware($route);
        $name = (string) $route->getName();

        $required = match (true) {
            str_starts_with($name, 'kitchen.') => [Authenticate::class.':kitchen', SetKitchenContext::class],
            str_starts_with($name, 'ops.') => [Authenticate::class.':operator'],
            default => [],
        };

        foreach (array_diff($required, $middleware) as $absent) {
            $missing[] = RouteList::label($route).' に '.$absent.' が無い';
        }

        if (! str_starts_with($name, 'public.')) {
            continue;
        }

        foreach ($middleware as $item) {
            $class = routeCoverageMiddlewareClass($item);

            if (is_a($class, AuthenticatesRequests::class, true)
                || is_a($class, AuthenticateWithBasicAuth::class, true)
                || is_a($class, SetKitchenContext::class, true)) {
                $missing[] = RouteList::label($route).' に '.$item.' がある';
            }
        }
    }

    expect($missing)->toBe([]);
});

it('公開の route の一覧（method・uri・name）は tests/Guard/PublicRoutes の物と同じ', function (): void {
    $expected = [];

    foreach (glob(__DIR__.'/PublicRoutes/*.php') ?: [] as $file) {
        /** @var list<array{0: string, 1: string, 2: string}> $entries */
        $entries = require $file;
        $expected = [...$expected, ...$entries];
    }

    // 同じ名前が 2 つあっても見落とさないように、名前で束ねずに並べて比べる
    $actual = array_map(
        fn (Route $route): array => [implode('|', $route->methods()), $route->uri(), (string) $route->getName()],
        RouteList::in('public.'),
    );

    sort($expected);
    sort($actual);

    expect($actual)->toBe($expected);
});

it('kitchen.* の route の引数と FormRequest の規則に、店の id が無い', function (): void {
    $found = [];

    $account = KitchenAccount::factory()->create();

    foreach (RouteList::in('kitchen.') as $route) {
        foreach ($route->parameterNames() as $parameter) {
            if (routeCoverageIsKitchenKey($parameter)) {
                $found[] = RouteList::label($route).' の引数 {'.$parameter.'}';
            }
        }

        foreach ($route->signatureParameters(['subClass' => FormRequest::class]) as $parameter) {
            $type = $parameter->getType();

            if (! $type instanceof ReflectionNamedType || ! is_a($type->getName(), FormRequest::class, true)) {
                continue;
            }

            try {
                $rules = routeCoverageRules($route, $type->getName(), $account);
            } catch (Throwable $e) {
                // 今の仕組みで規則を作れない形。どの FormRequest かを出して落とす
                $found[] = RouteList::label($route).' の '.$type->getName().' の rules() を作れない: '.$e::class.' '.$e->getMessage();

                continue;
            }

            foreach (array_keys($rules) as $field) {
                foreach (explode('.', (string) $field) as $segment) {
                    if (routeCoverageIsKitchenKey($segment, allowBare: true)) {
                        $found[] = RouteList::label($route).' の '.$type->getName().' の規則 '.$field;
                    }
                }
            }
        }
    }

    expect($found)->toBe([]);
});

it('GET・HEAD 以外の route は全部 CSRF の検査を通る。外すのは決めた route だけ', function (): void {
    $unchecked = [];
    $csrfClasses = [PreventRequestForgery::class];

    foreach (RouteList::all() as $route) {
        $classes = array_map(routeCoverageMiddlewareClass(...), routeCoverageMiddleware($route));
        $csrf = array_filter($classes, fn (string $class): bool => is_a($class, PreventRequestForgery::class, true));
        $csrfClasses = [...$csrfClasses, ...$csrf];

        if (array_diff($route->methods(), ['GET', 'HEAD']) === []
            || in_array($route->getName(), ROUTE_COVERAGE_CSRF_EXEMPT, true)) {
            continue;
        }

        if ($csrf === []) {
            $unchecked[] = RouteList::label($route);
        }
    }

    expect($unchecked)->toBe([]);

    // 道（except）で外すのも、外してよい route の道だけ
    $exemptUris = array_map(
        fn (Route $route): string => $route->uri(),
        array_filter(RouteList::all(), fn (Route $route): bool => in_array($route->getName(), ROUTE_COVERAGE_CSRF_EXEMPT, true)),
    );

    foreach (array_unique($csrfClasses) as $class) {
        /** @var PreventRequestForgery $middleware */
        $middleware = app($class);

        foreach ($middleware->getExcludedPaths() as $path) {
            expect(in_array(trim((string) $path, '/'), $exemptUris, true))->toBeTrue("{$class} が {$path} を外している");
        }
    }
});
