<?php

declare(strict_types=1);

/*
| どこからも呼ばれていない Blade の画面（resources/views の下・components・layouts・errors・mail を含む）を見つける。
| ファイルを読むだけ。アプリも DB も起こさない。
|
| 1. PHP のコード（app・bootstrap・config・routes）の中の呼び方を数える。tests の中の呼び方は数えない（テストだけが使う画面は使っていない）。
|    - view('…')・->view('…')・View::make('…')・View::first([…]) の最初の引数（三項の両方の枝も数える）
|    - Route::view(…) の引数
|    - Mailable の Content の view: / html: / text: / markdown:
| 2. そこから Blade の中の呼び方をたどる（呼ばれていない画面からしか呼ばれない部品は、使っていないとする）。
|    - @extends・@include・@includeIf・@includeWhen・@includeUnless・@includeFirst・@each・@component の引数
|    - <x-名前>（無名の部品・resources/views/components/名前.blade.php か 名前/index.blade.php）
| 3. 注釈（PHP の // と /* *\/・Blade の {{-- --}}）の中の名前は数えない。
| 誤りなく判定できない物（名前で呼ばない画面）は UNUSED_VIEWS_EXEMPT に理由を書いて外す。
*/

/** 名前で呼ぶ所が無い画面（view の名前 => 理由）。ここに載せた物も、そこから呼ぶ部品をたどる。 */
const UNUSED_VIEWS_EXEMPT = [
    'errors.404' => 'Laravel が HTTP の状態の番号で選ぶ（見つからない・abort(404)）',
    'errors.419' => 'Laravel が HTTP の状態の番号で選ぶ（CSRF のトークンの期限切れ）',
    'errors.429' => 'Laravel が HTTP の状態の番号で選ぶ（レート制限）',
    'errors.500' => 'Laravel が HTTP の状態の番号で選ぶ（例外）',
    'errors.503' => 'Laravel が HTTP の状態の番号で選ぶ（メンテナンス中）',
];

function unusedViewsRoot(): string
{
    return dirname(__DIR__, 2);
}

/**
 * dir の下の、名前が suffix で終わるファイル（根からの相対パス・並びは決まった順）。
 *
 * @return list<string>
 */
function unusedViewsFiles(string $dir, string $suffix): array
{
    $root = unusedViewsRoot();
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

/**
 * 全部の画面（view の名前 => Blade の中身・注釈は外す）。
 *
 * @return array<string, string>
 */
function unusedViewsAll(): array
{
    $views = [];

    foreach (unusedViewsFiles('resources/views', '.blade.php') as $file) {
        $name = str_replace('/', '.', substr($file, strlen('resources/views/'), -strlen('.blade.php')));
        $views[$name] = unusedViewsStripBladeComments((string) file_get_contents(unusedViewsRoot().'/'.$file));
    }

    return $views;
}

function unusedViewsStripBladeComments(string $source): string
{
    return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
}

function unusedViewsStripPhpComments(string $source): string
{
    $code = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        $code .= is_array($token) ? $token[1] : $token;
    }

    return $code;
}

/**
 * offset の開き括弧の後ろの引数の中の、字の値（'…' と "…"）を拾う。
 * firstOnly なら最初の引数（深さ 0 の , まで）だけを見る。
 *
 * @return list<string>
 */
function unusedViewsStringsInArguments(string $source, int $offset, bool $firstOnly): array
{
    $strings = [];
    $depth = 0;
    $length = strlen($source);

    for ($i = $offset; $i < $length; $i++) {
        $char = $source[$i];

        if ($char === '\'' || $char === '"') {
            $end = $i + 1;

            while ($end < $length && $source[$end] !== $char) {
                $end += $source[$end] === '\\' ? 2 : 1;
            }

            $strings[] = substr($source, $i + 1, $end - $i - 1);
            $i = $end;

            continue;
        }

        if (in_array($char, ['(', '[', '{'], true)) {
            $depth++;
        } elseif (in_array($char, [')', ']', '}'], true)) {
            if ($depth === 0) {
                break;
            }

            $depth--;
        } elseif ($char === ',' && $depth === 0 && $firstOnly) {
            break;
        }
    }

    return $strings;
}

/**
 * 字の中で呼んでいる view の名前（部品は components.名前 と components.名前.index の両方を返す）。注釈は先に外しておく。
 *
 * @return list<string>
 */
function unusedViewsReferences(string $source): array
{
    $names = [];
    $calls = [
        // 最初の引数が名前
        '/(?<![\w$>:])view\(|->view\(|View::(?:make|first)\(/' => true,
        // 引数のどれかが名前（@includeWhen などは 2 つ目・Route::view は 2 つ目）
        '/Route::view\(|@(?:extends|include|includeIf|includeWhen|includeUnless|includeFirst|each|component)\s*\(/' => false,
    ];

    foreach ($calls as $pattern => $firstOnly) {
        preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [$match, $offset]) {
            array_push($names, ...unusedViewsStringsInArguments($source, $offset + strlen($match), $firstOnly));
        }
    }

    preg_match_all('/\b(?:view|html|text|markdown):\s*[\'"]([\w.\/-]+)[\'"]/', $source, $named);
    array_push($names, ...$named[1]);

    preg_match_all('/<x-([a-z0-9][a-z0-9.-]*)/', $source, $components);

    foreach ($components[1] as $component) {
        if ($component !== 'slot') {
            array_push($names, 'components.'.$component, 'components.'.$component.'.index');
        }
    }

    return array_values(array_unique($names));
}

/**
 * roots から Blade の中の呼び方をたどり、たどり着けない画面を返す（並びは名前の順）。
 *
 * @param  list<string>  $roots
 * @param  array<string, string>  $views  view の名前 => Blade の中身
 * @return list<string>
 */
function unusedViewsUnreached(array $roots, array $views): array
{
    $reached = [];
    $queue = array_values(array_filter($roots, fn (string $name): bool => isset($views[$name])));

    while ($queue !== []) {
        $name = array_shift($queue);

        if (isset($reached[$name])) {
            continue;
        }

        $reached[$name] = true;

        foreach (unusedViewsReferences($views[$name]) as $reference) {
            if (isset($views[$reference]) && ! isset($reached[$reference])) {
                $queue[] = $reference;
            }
        }
    }

    $unreached = array_values(array_diff(array_keys($views), array_keys($reached)));
    sort($unreached);

    return $unreached;
}

/**
 * PHP のコード（app・bootstrap・config・routes）から呼んでいる view の名前。
 *
 * @return list<string>
 */
function unusedViewsPhpReferences(): array
{
    $names = [];

    foreach (['app', 'bootstrap/app.php', 'config', 'routes'] as $dir) {
        foreach (unusedViewsFiles($dir, '.php') as $file) {
            array_push($names, ...unusedViewsReferences(unusedViewsStripPhpComments((string) file_get_contents(unusedViewsRoot().'/'.$file))));
        }
    }

    return array_values(array_unique($names));
}

it('どこからも呼ばれていない Blade の画面が無い', function (): void {
    $unreached = unusedViewsUnreached([...unusedViewsPhpReferences(), ...array_keys(UNUSED_VIEWS_EXEMPT)], unusedViewsAll());

    expect($unreached)->toBe([]);
});

it('外す表の画面は全部あり、名前で呼ぶ所が無い（呼ぶ所ができたら表から外す）', function (): void {
    $views = unusedViewsAll();
    $referenced = unusedViewsPhpReferences();

    foreach ($views as $source) {
        array_push($referenced, ...unusedViewsReferences($source));
    }

    foreach (array_keys(UNUSED_VIEWS_EXEMPT) as $name) {
        expect($views)->toHaveKey($name)
            ->and($referenced)->not->toContain($name);
    }
});

it('呼び方 :dataset を数える', function (string $source, array $expected): void {
    expect(unusedViewsReferences($source))->toBe($expected);
})->with([
    'view の helper' => ["return view('kitchen.home', ['name' => 'kitchen.shop']);", ['kitchen.home']],
    '三項の両方の枝' => ["return view(\$sent ? 'ops.forgot-sent' : 'ops.forgot');", ['ops.forgot-sent', 'ops.forgot']],
    'response の view' => ["return response()->view('g.order', [], 200);", ['g.order']],
    'View の facade' => ["View::make('a.b'); View::first(['c.d', 'e.f']);", ['a.b', 'c.d', 'e.f']],
    'Route::view' => ["Route::view('/__ui', 'dev.ui')->name('ui');", ['/__ui', 'dev.ui']],
    'Mailable の Content' => ["return new Content(text: 'mail.alert', html: \"mail.alert-html\");", ['mail.alert', 'mail.alert-html']],
    '@extends と @include' => ["@extends('layouts.ops')\n@include('ops.partials.link-form', ['x' => 1])", ['layouts.ops', 'ops.partials.link-form', 'x']],
    '@includeWhen の 2 つ目' => ["@includeWhen(\$flag, 'g.partials.notice')", ['g.partials.notice']],
    '無名の部品' => ['<x-field name="a" /><x-confirm-twice>', ['components.field', 'components.field.index', 'components.confirm-twice', 'components.confirm-twice.index']],
    '部品の中の slot は数えない' => ['<x-slot:title>題</x-slot:title>', []],
    '名前の似た関数は数えない' => ["preview('a.b'); \$review('c.d'); \$this->overview('e.f');", []],
    'Mailable の Content の view と markdown' => ["return new Content(view: 'mail.a', markdown: 'mail.b');", ['mail.a', 'mail.b']],
    '@includeIf・@includeUnless・@includeFirst' => ["@includeIf('a.b')\n@includeUnless(\$x, 'c.d')\n@includeFirst(['e.f', 'g.h'])", ['a.b', 'c.d', 'e.f', 'g.h']],
    '@each と @component' => ["@each('g.row', \$items, 'item', 'g.empty')\n@component('components.old')", ['g.row', 'item', 'g.empty', 'components.old']],
    '入れ子の部品' => ['<x-ops.card />', ['components.ops.card', 'components.ops.card.index']],
]);

it('注釈の中の名前は数えない', function (): void {
    $php = "<?php\n// view('a.b')\n/** @see view('c.d') */\nreturn view('e.f');";
    $blade = "{{-- @include('g.h') --}}\n@include('i.j')";

    expect(unusedViewsReferences(unusedViewsStripPhpComments($php)))->toBe(['e.f'])
        ->and(unusedViewsReferences(unusedViewsStripBladeComments($blade)))->toBe(['i.j']);
});

it('呼ばれていない画面と、そこからしか呼ばれない部品を見つける', function (): void {
    $views = [
        'page' => "@extends('layouts.app')\n<x-button />",
        'layouts.app' => "@include('partials.head')",
        'partials.head' => '',
        'components.button' => '',
        'old' => "@include('partials.only-old')\n<x-legacy />",
        'partials.only-old' => '',
        'components.legacy' => '',
    ];

    expect(unusedViewsUnreached(['page'], $views))->toBe(['components.legacy', 'old', 'partials.only-old'])
        ->and(unusedViewsUnreached(['page', 'old', 'no.such.view'], $views))->toBe([]);
});
