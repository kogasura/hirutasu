<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

uses(RefreshDatabase::class);

/*
| 店をまたぐテスト（設計書 §11-2 の 5）。kitchen.* の route の一覧から作る。
| 店 A のオーナーでログインして、
|   (a) 行の id を受ける route に店 B の行の id を入れると 404。
|   (b) 店 A の GET の応答に、店 B の印（品名・受取番号・住所など）が出ない。
|
| route の引数ごとに「行を作る関数」を tests/Guard/CrossKitchen/*.php に登録する（機能の PR ごとにファイルを 1 つ足す）。
| ファイルは [引数の名前 => 関数] を返す。関数は店を受けて、その店の行を作り、次を返す:
|   value: route に入れる値（行の id など）
|   marks: 応答に出たら漏れとみなす字（品名・受取番号・住所など）
|   row:   行の id か（省くと true）。日付などの店の物でない値は false にして (a) から外す
| 行は kitchen_id を渡して作る（作る間は店の文脈を張らない）。
| 引数があるのに登録が無い route は落とす。
*/

/**
 * kitchen.* の route。
 *
 * @return list<Route>
 */
function crossKitchenRoutes(): array
{
    return array_values(array_filter(
        RouteFacade::getRoutes()->getRoutes(),
        fn (Route $route): bool => str_starts_with((string) $route->getName(), 'kitchen.'),
    ));
}

/**
 * 登録した行を作る関数（引数の名前 → 関数）。
 *
 * @return array<string, Closure(Kitchen): array{value: int|string, marks: list<string>, row?: bool}>
 */
function crossKitchenMakers(): array
{
    $makers = [];

    foreach (glob(__DIR__.'/CrossKitchen/*.php') ?: [] as $file) {
        /** @var array<string, Closure(Kitchen): array{value: int|string, marks: list<string>, row?: bool}> $entries */
        $entries = require $file;

        foreach ($entries as $parameter => $maker) {
            expect($makers)->not->toHaveKey($parameter, "{$parameter} の登録が 2 か所にある");
            $makers[$parameter] = $maker;
        }
    }

    return $makers;
}

/**
 * 登録した関数で、店の行を引数ごとに作る。
 *
 * @param  array<string, Closure(Kitchen): array{value: int|string, marks: list<string>, row?: bool}>  $makers
 * @return array<string, array{value: int|string, marks: list<string>, row: bool}>
 */
function crossKitchenRows(array $makers, Kitchen $kitchen): array
{
    $rows = [];

    foreach ($makers as $parameter => $maker) {
        $made = $maker($kitchen);

        expect($made['value'] ?? null)->not->toBeNull("{$parameter} の関数が value を返さない");

        foreach ($made['marks'] as $mark) {
            expect($mark)->toBeString()->not->toBe('', "{$parameter} の関数が空の印を返した");
        }

        $rows[$parameter] = ['value' => $made['value'], 'marks' => $made['marks'], 'row' => $made['row'] ?? true];
    }

    return $rows;
}

/** route の見出し（例: GET|HEAD kitchen/items/{item} kitchen.items.show） */
function crossKitchenLabel(Route $route): string
{
    return implode('|', $route->methods()).' '.$route->uri().' '.$route->getName();
}

/** route を叩く method（HEAD は GET と同じなので外す） */
function crossKitchenMethod(Route $route): string
{
    return array_values(array_diff($route->methods(), ['HEAD']))[0] ?? 'GET';
}

/**
 * 応答の本文（流す形の返事も読む）。
 *
 * @param  TestResponse<Response>  $response
 */
function crossKitchenBody(TestResponse $response): string
{
    return $response->baseResponse instanceof StreamedResponse
        ? (string) $response->streamedContent()
        : (string) $response->getContent();
}

beforeEach(function (): void {
    $this->makers = crossKitchenMakers();
    $this->kitchenB = Kitchen::factory()->create();
    $this->ownerA = KitchenAccount::factory()->create(['kitchen_id' => Kitchen::factory()->create()->id]);
});

it('kitchen.* の route の引数は全部、行を作る関数が登録してある', function (): void {
    $missing = [];

    foreach (crossKitchenRoutes() as $route) {
        foreach (array_diff($route->parameterNames(), array_keys($this->makers)) as $parameter) {
            $missing[] = crossKitchenLabel($route).' の {'.$parameter.'}';
        }
    }

    expect($missing)->toBe([]);
});

it('(a) 行の id を受ける route に店 B の行の id を入れると 404', function (): void {
    $kitchenA = $this->ownerA->kitchen;
    assert($kitchenA instanceof Kitchen);
    $rowsA = crossKitchenRows($this->makers, $kitchenA);
    $rowsB = crossKitchenRows($this->makers, $this->kitchenB);
    $leaks = [];

    foreach (crossKitchenRoutes() as $route) {
        $parameters = $route->parameterNames();

        // 登録の無い引数は、上の「登録してある」のテストが落とす
        if (array_diff($parameters, array_keys($rowsA)) !== []) {
            continue;
        }

        $values = array_map(fn (string $parameter): int|string => $rowsA[$parameter]['value'], array_combine($parameters, $parameters));

        foreach ($parameters as $parameter) {
            if (! $rowsB[$parameter]['row']) {
                continue;
            }

            $url = route((string) $route->getName(), [$parameter => $rowsB[$parameter]['value']] + $values);
            $status = $this->actingAs($this->ownerA, 'kitchen')->call(crossKitchenMethod($route), $url)->getStatusCode();

            if ($status !== 404) {
                $leaks[] = crossKitchenLabel($route).' の {'.$parameter.'} に店 B の行で '.$status;
            }
        }
    }

    expect($leaks)->toBe([]);
});

it('(b) 店 A の GET の応答に店 B の印が出ない', function (): void {
    $kitchenA = $this->ownerA->kitchen;
    assert($kitchenA instanceof Kitchen);
    $rowsA = crossKitchenRows($this->makers, $kitchenA);
    $marksB = array_merge(...array_values(array_map(
        fn (array $row): array => $row['marks'],
        crossKitchenRows($this->makers, $this->kitchenB),
    )));
    $leaks = [];

    foreach (crossKitchenRoutes() as $route) {
        if (! in_array('GET', $route->methods(), true)) {
            continue;
        }

        $parameters = $route->parameterNames();

        // 登録の無い引数は、上の「登録してある」のテストが落とす
        if (array_diff($parameters, array_keys($rowsA)) !== []) {
            continue;
        }

        $values = array_map(fn (string $parameter): int|string => $rowsA[$parameter]['value'], array_combine($parameters, $parameters));
        $response = $this->actingAs($this->ownerA, 'kitchen')->get(route((string) $route->getName(), $values));

        // 店 A の行で開けないと、印が出ないことを確かめられない
        if ($response->getStatusCode() >= 400) {
            $leaks[] = crossKitchenLabel($route).' が店 A の行で '.$response->getStatusCode();

            continue;
        }

        $body = crossKitchenBody($response);

        foreach ($marksB as $mark) {
            if (str_contains($body, $mark)) {
                $leaks[] = crossKitchenLabel($route).' に店 B の印「'.$mark.'」';
            }
        }
    }

    expect($leaks)->toBe([]);
});
