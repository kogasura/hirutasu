<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Models\Order;
use App\Models\ServiceDay;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Unguarded;

/*
| 状態の列を書く所を 1 つにする（設計書 §11-2 の 7）を、Reflection とファイルの読みで確かめる。アプリも DB も起こさない。
| 1. 状態の列を持つモデルは、一括で埋められる列を持たない（$fillable は空・$guarded は全部）。
| 2. app の中で StateWrites::run を呼ぶのは App\Services の下だけ。
*/

function fillableRoot(): string
{
    return dirname(__DIR__, 2);
}

it(':dataset は一括で埋められる列を持たず、属性でも外していない', function (string $class): void {
    $reflection = new ReflectionClass($class);
    $defaults = $reflection->getDefaultProperties();

    expect($defaults['fillable'])->toBe([]);
    expect($defaults['guarded'])->toBe(['*']);

    foreach ([Fillable::class, Guarded::class, Unguarded::class] as $attribute) {
        expect($reflection->getAttributes($attribute))->toBe([]);
    }
})->with([
    'Kitchen' => Kitchen::class,
    'KitchenAccount' => KitchenAccount::class,
    'Operator' => Operator::class,
    'Order' => Order::class,
    'ServiceDay' => ServiceDay::class,
]);

/**
 * PHP のコードが StateWrites::run を呼ぶか（注釈は外して見る）。
 * 呼び出し・first-class callable・配列の callable・別名での取り込み（別名なら名前の grep を抜けられる）を見つける。
 */
function fillableCallsStateWritesRun(string $source): bool
{
    $code = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        $code .= is_array($token) ? $token[1] : $token;
    }

    if (preg_match('/\bStateWrites\b/', $code) !== 1) {
        return false;
    }

    return preg_match('/StateWrites\s*::\s*run\b|StateWrites\s+as\s+\w+|[\'"]run[\'"]/i', $code) === 1;
}

it('StateWrites::run の呼び方を見つけ、注釈の中の名前は数えない', function (string $source, bool $expected): void {
    expect(fillableCallsStateWritesRun("<?php\n".$source))->toBe($expected);
})->with([
    '呼び出し' => ['StateWrites::run(fn () => 1);', true],
    '空白を挟む' => ['StateWrites :: run(fn () => 1);', true],
    'first-class callable' => ['$f = StateWrites::run(...);', true],
    '配列の callable' => ['call_user_func([StateWrites::class, \'run\'], fn () => 1);', true],
    '別名' => ["use App\\Support\\StateWrites as W;\nW::run(fn () => 1);", true],
    '印を見るだけ' => ['StateWrites::active();', false],
    '注釈の中' => ["// StateWrites::run の中で書く\n/** StateWrites::run */\nStateWrites::active();", false],
]);

it('app の中で StateWrites::run を呼ぶのは App\Services の下だけ', function (): void {
    $root = fillableRoot();
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS));
    $offenders = [];

    foreach ($iterator as $file) {
        $path = substr((string) $file, strlen($root) + 1);

        // StateWrites の中身（run の定義）は除く
        if (! str_ends_with($path, '.php') || str_starts_with($path, 'app/Services/') || $path === 'app/Support/StateWrites.php') {
            continue;
        }

        if (fillableCallsStateWritesRun((string) file_get_contents((string) $file))) {
            $offenders[] = $path;
        }
    }

    sort($offenders);

    expect($offenders)->toBe([]);
});
