<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;

/*
| どこからも使われていない app/ の下のクラス・interface・enum・trait（PHP のファイル丸ごと）を見つける。
| shipmonk/dead-code-detector は使っていないメソッドを見るが、使っていないクラスは見ない（#96）。
| ファイルを読むだけ。DB は使わない（Laravel が見つけたコマンドとリスナーを見るので、アプリは起こす）。
|
| 1. 名前の参照を数える（注釈の中は数えない）。
|    - PHP: use・::class・new・extends・implements・型・属性・trait の use・静的な呼び出し（use と名前空間で FQCN に直す）と、字の中の FQCN（'App\Models\Order'）
|    - Blade: 字の中の FQCN（\App\Support\Assets・@use('App\…')・@inject）
| 2. 本番のコードの入口からたどる（使っていないクラスからしか使われない物は、使っていないとする）。入口は:
|    - config・routes・database/migrations・bootstrap（app.php・providers.php）・resources/views・phpstan の中の参照
|    - Laravel が名前でなく場所で見つけて、本当に登録した物（app/Console/Commands のコマンド・app/Listeners のリスナー）
|    - Policy の自動の見つけ方・app/View/Components の Blade 部品（<x-foo>）は数えない（今は無い）。足すときは、ここに入口を足すか表に書く。
| 3. tests・database/factories・database/seeders の中の参照は数えない（試験と手元のための物。factory は require-dev の faker が要り、本番では動かない）。
|    試験だけが使うクラスは、本番で使っていない。落ちたときは「試験だけから参照」と出す。
| 誤りなく判定できない物は UNUSED_CLASSES_EXEMPT に 1 つずつ理由を書いて外す。
*/

/** 名前で参照する所が無いクラス（FQCN => 理由）。ここに載せた物も、そこから参照する物をたどる。 */
const UNUSED_CLASSES_EXEMPT = [
    'App\\Models\\User' => 'Laravel の雛形のまま。D-03 で User の仕組みは使わない。users の表と一緒に消す（表の削除は Expand-Contract で別の PR）。今は tests/PHPStan/data の題材と StoresDatesInUtcTest の users の行が使う',
];

function unusedClassesRoot(): string
{
    return dirname(__DIR__, 2);
}

/**
 * dir の下の、名前が suffix で終わるファイル（根からの相対パス・並びは決まった順）。
 *
 * @return list<string>
 */
function unusedClassesFiles(string $dir, string $suffix): array
{
    $root = unusedClassesRoot();
    $path = $root.'/'.$dir;

    if (is_file($path)) {
        return [$dir];
    }

    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
        /** @var SplFileInfo $file */
        $relative = substr($file->getPathname(), strlen($root) + 1);

        if ($file->isFile() && str_ends_with($relative, $suffix)) {
            $files[] = $relative;
        }
    }

    sort($files);

    return $files;
}

function unusedClassesRead(string $file): string
{
    return (string) file_get_contents(unusedClassesRoot().'/'.$file);
}

/**
 * 注釈と空白を外した PHP のトークン。
 *
 * @return list<array{0: int, 1: string, 2: int}|string>
 */
function unusedClassesTokens(string $source): array
{
    return array_values(array_filter(
        token_get_all($source),
        fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
    ));
}

/**
 * 字の中の FQCN（App\ で始まる物・\\ は \ に直す）。
 *
 * @return list<string>
 */
function unusedClassesStringReferences(string $text): array
{
    preg_match_all('/\bApp(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+/', str_replace('\\\\', '\\', $text), $matches);

    return $matches[0];
}

/**
 * PHP の字の中で参照しているクラスの FQCN（クラスでない名前も混ざる。宣言した名前と突き合わせて使う）。
 *
 * @return list<string>
 */
function unusedClassesPhpReferences(string $source): array
{
    $tokens = unusedClassesTokens($source);
    $count = count($tokens);
    $namespace = '';
    /** @var array<string, string> $imports 別名 => FQCN */
    $imports = [];
    $names = [];
    $depth = 0;
    // 属性の #[ … ] の中の [ ] の深さ（0 なら属性の外）
    $attribute = 0;

    $resolve = function (string $name) use (&$namespace, &$imports): string {
        $first = explode('\\', $name, 2);

        if (isset($imports[$first[0]])) {
            return $imports[$first[0]].(isset($first[1]) ? '\\'.$first[1] : '');
        }

        return $namespace === '' ? $name : $namespace.'\\'.$name;
    };

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];

        if (! is_array($token)) {
            if ($token === '{') {
                $depth++;
            } elseif ($token === '}') {
                $depth--;
            } elseif ($token === '[' && $attribute > 0) {
                $attribute++;
            } elseif ($token === ']' && $attribute > 0) {
                $attribute--;
            }

            continue;
        }

        [$id, $text] = $token;
        $previous = $tokens[$i - 1] ?? null;
        $previousId = is_array($previous) ? $previous[0] : null;

        if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
        } elseif ($id === T_ATTRIBUTE) {
            $attribute = 1;
        } elseif ($id === T_NAMESPACE && is_array($tokens[$i + 1] ?? null) && in_array($tokens[$i + 1][0], [T_STRING, T_NAME_QUALIFIED], true)) {
            $namespace = $tokens[++$i][1];
            $imports = [];
        } elseif ($id === T_USE && $depth === 0 && ($tokens[$i + 1] ?? null) !== '(') {
            // 取り込み（use A\B;・use A\B as C;・use A\{B, C as D};）。use function・use const は飛ばす。クロージャの use (…) は取り込みでない
            $skip = is_array($tokens[$i + 1] ?? null) && in_array($tokens[$i + 1][0], [T_FUNCTION, T_CONST], true);
            $prefix = '';
            $current = null;
            $alias = null;

            for ($i++; $i < $count; $i++) {
                $part = $tokens[$i];
                $partId = is_array($part) ? $part[0] : $part;

                if (in_array($partId, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    if (is_array($tokens[$i - 1]) && $tokens[$i - 1][0] === T_AS) {
                        $alias = $part[1];
                    } else {
                        $current = $prefix.ltrim($part[1], '\\');
                    }
                } elseif ($partId === T_NS_SEPARATOR && $current !== null) {
                    $prefix = $current.'\\';
                    $current = null;
                } elseif (in_array($partId, [',', '}', ';'], true)) {
                    if ($current !== null && ! $skip) {
                        $imports[$alias ?? substr((string) strrchr('\\'.$current, '\\'), 1)] = $current;
                        $names[] = $current;
                    }

                    $current = null;
                    $alias = null;

                    if ($partId === '}') {
                        $prefix = '';
                    } elseif ($partId === ';') {
                        break;
                    }
                }
            }
        } elseif ($id === T_NAME_FULLY_QUALIFIED) {
            $names[] = ltrim($text, '\\');
        } elseif ($id === T_NAME_RELATIVE) {
            $names[] = $namespace.substr($text, strlen('namespace'));
        } elseif ($id === T_NAME_QUALIFIED) {
            $names[] = $resolve($text);
        } elseif ($id === T_STRING) {
            // メソッド・プロパティ・定数・関数の名前と、名前つきの引数（reason:）・関数の呼び出し（view(…)）は飛ばす
            // 属性のまとめ書き（#[A, B(1)]）の 2 つ目からの B( は名前
            $next = $tokens[$i + 1] ?? null;
            $isName = ! in_array($previousId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_CASE], true)
                && $next !== ':'
                && ($next !== '(' || in_array($previousId, [T_NEW, T_ATTRIBUTE], true) || ($attribute > 0 && $previous === ','));

            if ($isName) {
                $names[] = $resolve($text);
            }
        } elseif ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
            array_push($names, ...unusedClassesStringReferences($text));
        }
    }

    return array_values(array_unique($names));
}

/**
 * Blade の字の中で参照しているクラスの FQCN（{{-- --}} の中は数えない）。
 *
 * @return list<string>
 */
function unusedClassesBladeReferences(string $source): array
{
    return array_values(array_unique(unusedClassesStringReferences((string) preg_replace('/\{\{--.*?--\}\}/s', '', $source))));
}

/**
 * PHP のファイルの中で宣言したクラス・interface・enum・trait の FQCN（無名のクラスと ::class は数えない）。
 *
 * @return list<string>
 */
function unusedClassesDeclared(string $source): array
{
    $tokens = unusedClassesTokens($source);
    $namespace = '';
    $declared = [];

    foreach ($tokens as $i => $token) {
        if (! is_array($token)) {
            continue;
        }

        $next = $tokens[$i + 1] ?? null;
        $previous = $tokens[$i - 1] ?? null;

        if ($token[0] === T_NAMESPACE && is_array($next) && in_array($next[0], [T_STRING, T_NAME_QUALIFIED], true)) {
            $namespace = $next[1];
        } elseif (in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)
            && is_array($next) && $next[0] === T_STRING
            && ! (is_array($previous) && in_array($previous[0], [T_DOUBLE_COLON, T_NEW], true))) {
            $declared[] = ($namespace === '' ? '' : $namespace.'\\').$next[1];
        }
    }

    return $declared;
}

/**
 * app/ の下で宣言した物と、その物のファイルの中の参照（FQCN => 参照の FQCN の一覧）。
 *
 * @return array<string, list<string>>
 */
function unusedClassesAppGraph(): array
{
    $graph = [];

    foreach (unusedClassesFiles('app', '.php') as $file) {
        $source = unusedClassesRead($file);
        $references = unusedClassesPhpReferences($source);

        foreach (unusedClassesDeclared($source) as $class) {
            $graph[$class] = $references;
        }
    }

    ksort($graph);

    return $graph;
}

/**
 * dirs の下の PHP と Blade の中の参照。
 *
 * @param  list<string>  $dirs
 * @return list<string>
 */
function unusedClassesReferencesIn(array $dirs): array
{
    $names = [];

    foreach ($dirs as $dir) {
        foreach (unusedClassesFiles($dir, '.php') as $file) {
            $source = unusedClassesRead($file);
            array_push($names, ...(str_ends_with($file, '.blade.php') ? unusedClassesBladeReferences($source) : unusedClassesPhpReferences($source)));
        }
    }

    return array_values(array_unique($names));
}

/**
 * 本番のコードの入口（app の外の参照）。
 *
 * @return list<string>
 */
function unusedClassesProductionRoots(): array
{
    return unusedClassesReferencesIn(['config', 'routes', 'database/migrations', 'bootstrap/app.php', 'bootstrap/providers.php', 'resources/views', 'phpstan']);
}

/**
 * 試験と手元のための物の中の参照（本番では動かない）。
 *
 * @return list<string>
 */
function unusedClassesTestRoots(): array
{
    return unusedClassesReferencesIn(['tests', 'database/factories', 'database/seeders']);
}

/**
 * Laravel が場所で見つけて登録した物（Artisan のコマンドと、イベントのリスナー）の FQCN。
 *
 * @return list<string>
 */
function unusedClassesFrameworkRegistered(): array
{
    $names = array_map(fn (object $command): string => $command::class, array_values(Artisan::all()));

    foreach (Event::getRawListeners() as $listeners) {
        foreach ($listeners as $listener) {
            if (is_string($listener)) {
                $names[] = explode('@', $listener, 2)[0];
            } elseif (is_array($listener) && is_string($listener[0] ?? null)) {
                $names[] = $listener[0];
            }
        }
    }

    return array_values(array_unique($names));
}

/**
 * roots からたどり着ける、graph の中の物。
 *
 * @param  list<string>  $roots
 * @param  array<string, list<string>>  $graph
 * @return array<string, true>
 */
function unusedClassesReached(array $roots, array $graph): array
{
    $reached = [];
    $queue = array_values(array_filter($roots, fn (string $name): bool => isset($graph[$name])));

    while ($queue !== []) {
        $name = array_shift($queue);

        if (isset($reached[$name])) {
            continue;
        }

        $reached[$name] = true;

        foreach ($graph[$name] as $reference) {
            if (isset($graph[$reference]) && ! isset($reached[$reference])) {
                $queue[] = $reference;
            }
        }
    }

    return $reached;
}

/**
 * roots からたどり着けない物（FQCN => 試験だけから参照 か どこからも参照なし・並びは名前の順）。
 *
 * @param  list<string>  $roots
 * @param  list<string>  $testRoots
 * @param  array<string, list<string>>  $graph
 * @return array<string, string>
 */
function unusedClassesUnreached(array $roots, array $testRoots, array $graph): array
{
    $reached = unusedClassesReached($roots, $graph);
    $reachedWithTests = unusedClassesReached([...$roots, ...$testRoots], $graph);
    $unreached = [];

    foreach (array_keys($graph) as $class) {
        if (! isset($reached[$class])) {
            $unreached[$class] = isset($reachedWithTests[$class]) ? '試験だけから参照' : 'どこからも参照なし';
        }
    }

    ksort($unreached);

    return $unreached;
}

it('どこからも使われていない app/ の下のクラスが無い（試験だけから使う物も落とす）', function (): void {
    $unreached = unusedClassesUnreached(
        [...unusedClassesProductionRoots(), ...unusedClassesFrameworkRegistered(), ...array_keys(UNUSED_CLASSES_EXEMPT)],
        unusedClassesTestRoots(),
        unusedClassesAppGraph(),
    );

    expect($unreached)->toBe([]);
});

it('外す表のクラスは全部あり、本番のコードからたどり着けない（たどり着けるようになったら表から外す）', function (): void {
    $graph = unusedClassesAppGraph();
    $reached = unusedClassesReached([...unusedClassesProductionRoots(), ...unusedClassesFrameworkRegistered()], $graph);

    $exempt = array_keys(UNUSED_CLASSES_EXEMPT);

    expect(array_values(array_diff($exempt, array_keys($graph))))->toBe([])
        ->and(array_values(array_intersect($exempt, array_keys($reached))))->toBe([]);
});

it('database/factories と database/seeders からだけ参照する物は、本番で使っていないとする（題材は User・消したら別の題材に替える）', function (): void {
    $graph = unusedClassesAppGraph();
    $reached = unusedClassesReached([...unusedClassesProductionRoots(), ...unusedClassesFrameworkRegistered()], $graph);

    expect(unusedClassesReferencesIn(['database/factories', 'database/seeders']))->toContain('App\\Models\\User')
        ->and($reached)->not->toHaveKey('App\\Models\\User');
});

it('app/Console/Commands のコマンドと app/Listeners のリスナーは、Laravel が見つけて登録している', function (): void {
    $registered = unusedClassesFrameworkRegistered();
    $located = array_filter(
        array_keys(unusedClassesAppGraph()),
        fn (string $class): bool => str_starts_with($class, 'App\\Console\\Commands\\') || str_starts_with($class, 'App\\Listeners\\'),
    );

    expect($located)->not->toBe([])
        ->and($registered)->toContain(...array_values($located));
});

it('PHP の参照 :dataset を数える', function (string $source, array $expected): void {
    expect(unusedClassesPhpReferences("<?php\n".$source))->toBe($expected);
})->with([
    'use と ::class' => ["use App\\Models\\Order;\nreturn Order::class;", ['App\\Models\\Order']],
    'use の別名' => ["use App\\Models\\Order as Row;\n\$x = new Row;", ['App\\Models\\Order']],
    'use のまとめ書き' => ["use App\\Models\\{Order, Site as Place};\nnew Place;", ['App\\Models\\Order', 'App\\Models\\Site']],
    'use function と use const は数えない' => ["use function App\\Support\\helper;\nuse const App\\Support\\LIMIT;", []],
    '同じ名前空間の new と型' => ["namespace App\\Domain\\Kitchen;\nfunction f(ReadinessItem \$item): ReadinessResult { return new ReadinessResult; }", ['App\\Domain\\Kitchen\\ReadinessItem', 'App\\Domain\\Kitchen\\ReadinessResult']],
    '名前空間つきの名前' => ["namespace App\\Http;\nuse App\\Support;\nSupport\\Assets::url('a'); \\App\\Domain\\Time\\JstDate::today(); namespace\\Kernel::boot();", ['App\\Support', 'App\\Support\\Assets', 'App\\Domain\\Time\\JstDate', 'App\\Http\\Kernel']],
    '属性と trait の use' => ["namespace App\\Services;\nuse App\\Support\\Database\\UnscopedAccess;\n#[UnscopedAccess(reason: 'x')]\nclass A { use Concerns\\Helps; }", ['App\\Support\\Database\\UnscopedAccess', 'App\\Services\\A', 'App\\Services\\Concerns\\Helps']],
    'メソッドと定数の名前は数えない' => ["namespace App;\n\$a->Order(); \$a?->Site; Foo::Bar; function Baz() {} const Qux = 1;", ['App\\Foo']],
    '字の中の FQCN' => ["\$a = 'App\\\\Models\\\\Order'; \$b = \"App\\\\Jobs\\\\RequestRefund\";", ['App\\Models\\Order', 'App\\Jobs\\RequestRefund']],
    'クロージャの use は取り込みでない' => ["namespace App;\nclass A { function f() { return function () use (\$x) { return new B; }; } }", ['App\\A', 'App\\B']],
    '一番外のクロージャの use も取り込みでない' => ["use App\\Models\\Order;\nit('x', function () use (\$a) { new Order; });\nuse App\\Models\\Site;\nnew Site;", ['App\\Models\\Order', 'App\\Models\\Site']],
    '一番外のクロージャの use の中の名前' => ["use App\\Http\\Controllers;\nRoute::get('/a', function () use (\$x) { return Controllers\\FooController::class; });", ['App\\Http\\Controllers', 'Route', 'App\\Http\\Controllers\\FooController']],
    '属性のまとめ書き' => ["namespace App;\n#[A, B(1), C([D::class])]\nclass X { function f() { return [g(1), h(2)]; } }", ['App\\A', 'App\\B', 'App\\C', 'App\\D', 'App\\X']],
]);

it('注釈の中の名前は数えない', function (): void {
    $php = "<?php\n// new App\\Models\\Order\n/** @see \\App\\Models\\Site */\n/* App\\Models\\Menu */\nreturn \\App\\Models\\Kitchen::class;";
    $blade = "{{-- \\App\\Models\\Order --}}\n{{ \\App\\Support\\Assets::url('x') }}\n@inject('qr', 'App\\Support\\Qr\\QrSvg')";

    expect(unusedClassesPhpReferences($php))->toBe(['App\\Models\\Kitchen'])
        ->and(unusedClassesBladeReferences($blade))->toBe(['App\\Support\\Assets', 'App\\Support\\Qr\\QrSvg']);
});

it('宣言を拾う（無名のクラスと ::class は拾わない）', function (): void {
    $source = "<?php\nnamespace App\\Domain;\nfinal class A { function f() { return [self::class, new class {}, A::class]; } }\ninterface B {}\ntrait C {}\nenum D: string { case X = 'x'; }";

    expect(unusedClassesDeclared($source))->toBe(['App\\Domain\\A', 'App\\Domain\\B', 'App\\Domain\\C', 'App\\Domain\\D']);
});

it('使っていないクラスと、そこからしか使われない物と、試験だけから使う物を見つける', function (): void {
    $graph = [
        'App\\Controller' => ['App\\Service', 'App\\Controller'],
        'App\\Service' => ['App\\Model'],
        'App\\Model' => [],
        'App\\Old' => ['App\\OnlyOld', 'App\\Old'],
        'App\\OnlyOld' => ['App\\Old'],
        'App\\TestHelper' => [],
    ];

    expect(unusedClassesUnreached(['App\\Controller', 'Illuminate\\Support\\Str'], ['App\\TestHelper', 'App\\Model'], $graph))
        ->toBe(['App\\Old' => 'どこからも参照なし', 'App\\OnlyOld' => 'どこからも参照なし', 'App\\TestHelper' => '試験だけから参照'])
        ->and(unusedClassesUnreached(['App\\Controller', 'App\\Old', 'App\\TestHelper'], [], $graph))->toBe([]);
});

it('app/Providers の provider は Laravel が読み込み、app/Http/Middleware の middleware は Laravel に登録されている（bootstrap の 2 つのファイルを入口に数えてよい）', function (): void {
    $classes = array_keys(unusedClassesAppGraph());
    $providers = array_values(array_filter($classes, fn (string $class): bool => str_starts_with($class, 'App\\Providers\\')));
    $middleware = array_values(array_filter($classes, fn (string $class): bool => str_starts_with($class, 'App\\Http\\Middleware\\')));

    /** @var Kernel $kernel */
    $kernel = app(Illuminate\Contracts\Http\Kernel::class);
    $registered = array_values(array_unique([
        ...$kernel->getGlobalMiddleware(),
        ...array_values($kernel->getMiddlewareAliases()),
        ...$kernel->getMiddlewarePriority(),
        ...array_merge(...array_values($kernel->getMiddlewareGroups())),
    ]));

    expect($providers)->not->toBe([])
        ->and(array_keys(app()->getLoadedProviders()))->toContain(...$providers)
        ->and($middleware)->not->toBe([])
        ->and($registered)->toContain(...$middleware);
});

it('外す表の理由は 1 つずつ書いてある（空の理由で外さない）', function (): void {
    $blank = array_filter(UNUSED_CLASSES_EXEMPT, fn (mixed $reason): bool => ! is_string($reason) || trim($reason) === '');

    expect($blank)->toBe([]);
});
