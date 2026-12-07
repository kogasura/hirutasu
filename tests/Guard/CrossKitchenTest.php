<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\RouteList;

uses(RefreshDatabase::class);

/*
| 店をまたぐテスト（設計書 §11-2 の 5）。kitchen.* の route の一覧から作る。
| 店 A のオーナーでログインして、
|   (a) 行の id を受ける route に店 B の行の id を入れると 404。
|   (b) 店 A の GET の応答に、店 B の印（品名・受取番号・住所など）が出ない。
|       開けたとみなすのは 200 だけ。3xx（ログインへ戻すなど）は落とす。戻すのが正しい GET は CROSS_KITCHEN_REDIRECTS に名前で書く。
|
| route の引数ごとに「行を作る関数」を tests/Guard/CrossKitchen/*.php に登録する（機能の PR ごとにファイルを 1 つ足す）。
| ファイルは [引数の名前 => 関数] を返す。関数は店を受けて、その店の行を作り、次を返す:
|   value: route に入れる値（行の id など）
|   marks: 応答に出たら漏れとみなす字（品名・受取番号・住所など）
|   row:   行の id か（省くと true）。日付などの店の物でない値は false にして (a) から外す
| 行は kitchen_id を渡して作る（作る間は店の文脈を張らない）。
| 契約: 店 A の印と店 B の印は 1 つも重ならない（重なると (b) が漏れを見分けられない）。テストで確かめる。
| 引数があるのに登録が無い route は落とす。
| 入れ子の引数（scopeBindings の親子・例: {site}/{order} の order は site の物）は、今の登録の形では表せない。
| 引数ごとに別の行を作るので、親子が合わない。入れ子の route が出る PR で、親を受けて子を作る形に広げる。
*/

/**
 * (b) で 200 でなくてよい GET の route の名前（戻すのが正しい物だけ）。前の休業日の画面は、お店の画面へ移すだけ（D-63）。
 * 前の品目の写真の画面は、弁当を直す画面へ移すだけ（ユーザーの決定 2026-12-07）。
 */
const CROSS_KITCHEN_REDIRECTS = ['kitchen.closures', 'kitchen.menu.photo'];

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

/**
 * route の引数ごとに、店 A の行の値を入れる。登録の無い引数があれば null（「登録してある」のテストが落とす）。
 *
 * @param  array<string, array{value: int|string, marks: list<string>, row: bool}>  $rowsA
 * @return array<string, int|string>|null
 */
function crossKitchenValues(Route $route, array $rowsA): ?array
{
    $parameters = $route->parameterNames();

    if (array_diff($parameters, array_keys($rowsA)) !== []) {
        return null;
    }

    return array_map(fn (string $parameter): int|string => $rowsA[$parameter]['value'], array_combine($parameters, $parameters));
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
    $this->kitchenA = Kitchen::factory()->create();
    $this->kitchenB = Kitchen::factory()->create();
    $this->ownerA = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchenA->id]);
    $this->rowsA = crossKitchenRows($this->makers, $this->kitchenA);
    $this->rowsB = crossKitchenRows($this->makers, $this->kitchenB);
});

it('kitchen.* の route の引数は全部、行を作る関数が登録してある', function (): void {
    $missing = [];

    foreach (RouteList::in('kitchen.') as $route) {
        foreach (array_diff($route->parameterNames(), array_keys($this->makers)) as $parameter) {
            $missing[] = RouteList::label($route).' の {'.$parameter.'}';
        }
    }

    expect($missing)->toBe([]);
});

it('登録した関数が返す店 A の印と店 B の印は 1 つも重ならない', function (): void {
    $marks = fn (array $rows): array => array_merge(...array_values(array_map(fn (array $row): array => $row['marks'], $rows)));

    expect(array_values(array_intersect($marks($this->rowsA), $marks($this->rowsB))))->toBe([]);
});

it('(a) 行の id を受ける route に店 B の行の id を入れると 404', function (): void {
    $leaks = [];

    foreach (RouteList::in('kitchen.') as $route) {
        $values = crossKitchenValues($route, $this->rowsA);

        if ($values === null) {
            continue;
        }

        foreach (array_keys($values) as $parameter) {
            if (! $this->rowsB[$parameter]['row']) {
                continue;
            }

            $url = route((string) $route->getName(), [$parameter => $this->rowsB[$parameter]['value']] + $values);
            $status = $this->actingAs($this->ownerA, 'kitchen')->call(RouteList::method($route), $url)->getStatusCode();

            if ($status !== 404) {
                $leaks[] = RouteList::label($route).' の {'.$parameter.'} に店 B の行で '.$status;
            }
        }
    }

    expect($leaks)->toBe([]);
});

it('(b) 店 A の GET の応答に店 B の印が出ない', function (): void {
    $marksB = array_merge(...array_values(array_map(fn (array $row): array => $row['marks'], $this->rowsB)));
    $leaks = [];

    foreach (RouteList::in('kitchen.') as $route) {
        $values = in_array('GET', $route->methods(), true) ? crossKitchenValues($route, $this->rowsA) : null;

        if ($values === null) {
            continue;
        }

        $response = $this->actingAs($this->ownerA, 'kitchen')->get(route((string) $route->getName(), $values));

        // 店 A の行で開けないと、印が出ないことを確かめられない。開けたとみなすのは 200 だけ（ログインへ戻すのも落とす）
        if ($response->getStatusCode() !== 200
            && ! in_array($route->getName(), CROSS_KITCHEN_REDIRECTS, true)) {
            $location = $response->headers->get('Location');
            $leaks[] = RouteList::label($route).' が店 A の行で '.$response->getStatusCode().($location !== null ? ' → '.$location : '');

            continue;
        }

        $body = crossKitchenBody($response);

        foreach ($marksB as $mark) {
            if (str_contains($body, $mark)) {
                $leaks[] = RouteList::label($route).' に店 B の印「'.$mark.'」';
            }
        }
    }

    expect($leaks)->toBe([]);
});
