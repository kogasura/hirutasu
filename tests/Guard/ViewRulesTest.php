<?php

declare(strict_types=1);

/*
| 画面の決まり（設計書 §7・§13-3・CLAUDE.md の「画面」）を、ファイルを読んで確かめる。アプリも DB も起こさない。
| 見る所: resources/views（Blade）・public/css（CSS）・public/js（vendor の下は外の物なので外す）。
| 注釈（Blade の {{-- --}}・CSS と JS の囲みの注釈）は決まりを説明する字が入るので、行の数を保ったまま外してから見る。
*/

/**
 * fetch( を使ってよいファイル（根からの相対パス）。完了画面の読み直し（orderStatus・M3 の PR-10a）と、
 * メニューの並び順の保存（menuSort・D-59）の 2 か所だけ。どちらのファイルの中でも 1 か所だけ。
 */
const VIEW_RULES_FETCH_ALLOWED = ['public/js/order.js', 'public/js/menu-sort.js'];

/** --gray-900 と同じ字の色（灰ではない）。白と黒も灰としない。 */
const VIEW_RULES_NOT_GRAY_HEX = ['1a1a1a', '000000', 'ffffff'];

/** 灰の色の名前（CSS の名前の色）。 */
const VIEW_RULES_GRAY_NAMES = [
    'gray', 'grey', 'darkgray', 'darkgrey', 'dimgray', 'dimgrey', 'lightgray', 'lightgrey', 'silver', 'gainsboro',
    'whitesmoke', 'slategray', 'slategrey', 'lightslategray', 'lightslategrey', 'darkslategray', 'darkslategrey',
];

function viewRulesRoot(): string
{
    return dirname(__DIR__, 2);
}

/**
 * dir の下の、名前が suffix で終わるファイル（根からの相対パス・並びは決まった順）。
 *
 * @param  list<string>  $exclude  外すフォルダ（根からの相対パス）
 * @return list<string>
 */
function viewRulesFiles(string $dir, string $suffix, array $exclude = []): array
{
    $root = viewRulesRoot();
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        $relative = substr($file->getPathname(), strlen($root) + 1);

        if (! $file->isFile() || ! str_ends_with($relative, $suffix)) {
            continue;
        }

        foreach ($exclude as $skip) {
            if (str_starts_with($relative, $skip.'/')) {
                continue 2;
            }
        }

        $files[] = $relative;
    }

    sort($files);

    return $files;
}

/**
 * 注釈を外す。行の数は保つ（違反の行の番号がずれないように、改行だけを残す）。
 */
function viewRulesStripComments(string $source, string $pattern): string
{
    return (string) preg_replace_callback(
        $pattern,
        fn (array $match): string => str_repeat("\n", substr_count($match[0], "\n")),
        $source,
    );
}

function viewRulesStripBladeComments(string $source): string
{
    return viewRulesStripComments($source, '/\{\{--.*?--\}\}/s');
}

function viewRulesStripCssComments(string $source): string
{
    return viewRulesStripComments($source, '#/\*.*?\*/#s');
}

/**
 * 中身の中の位置（バイトのずれ）を行の番号にする。
 */
function viewRulesLine(string $source, int $offset): int
{
    return substr_count(substr($source, 0, $offset), "\n") + 1;
}

/**
 * 中身から pattern に当たる所を「何行目: 当たった字」の形で返す。
 *
 * @return list<string>
 */
function viewRulesMatches(string $source, string $pattern): array
{
    preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);

    return array_map(
        fn (array $match): string => viewRulesLine($source, $match[1]).': '.trim($match[0]),
        $matches[0],
    );
}

/** (1) Livewire の wire: */
function viewRulesWire(string $blade): array
{
    return viewRulesMatches(viewRulesStripBladeComments($blade), '/(?<![\w-])wire:/');
}

/** (2) fetch( */
function viewRulesFetch(string $source): array
{
    return viewRulesMatches(viewRulesStripCssComments(viewRulesStripBladeComments($source)), '/(?<![\w$])fetch\s*\(/');
}

/**
 * 属性の値が名前（英数字の識別子）でない物を返す。値の無い属性も名前が無いので当てる。
 * name は属性の名前の正規表現（前に付く字の見張りも含める）。
 *
 * @return list<string>
 */
function viewRulesNotName(string $blade, string $name): array
{
    $source = viewRulesStripBladeComments($blade);
    preg_match_all('/'.$name.'(?![\w-])(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]*)))?/i', $source, $matches, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

    $found = [];

    foreach ($matches[0] as $i => [$text, $offset]) {
        $value = $matches[1][$i][0] ?? $matches[2][$i][0] ?? $matches[3][$i][0] ?? null;

        if ($value === null || preg_match('/\A[A-Za-z][A-Za-z0-9]*\z/', $value) !== 1) {
            $found[] = viewRulesLine($source, (int) $offset).': '.trim((string) $text);
        }
    }

    return $found;
}

/** (3) x-data の値が名前（英数字の識別子）でない物。値の無い x-data も名前が無いので当てる。 */
function viewRulesXData(string $blade): array
{
    return viewRulesNotName($blade, '(?<![\w:.-])x-data');
}

/** (4) src の無い <script>（インラインの script） */
function viewRulesInlineScript(string $blade): array
{
    $source = viewRulesStripBladeComments($blade);
    preg_match_all('/<script\b([^>]*)>/i', $source, $matches, PREG_OFFSET_CAPTURE);

    $found = [];

    foreach ($matches[0] as $i => [$text, $offset]) {
        if (preg_match('/(?<![\w:-])src\s*=/i', $matches[1][$i][0]) !== 1) {
            $found[] = viewRulesLine($source, $offset).': '.trim($text);
        }
    }

    return $found;
}

/** (5) style 属性（Blade の @style も style 属性を作るので当てる） */
function viewRulesStyleAttribute(string $blade): array
{
    return viewRulesMatches(viewRulesStripBladeComments($blade), '/(?<![\w:.@-])style\s*=|@style\s*\(/i');
}

/** (8) <style> の要素（インラインの style は CSP で止まる） */
function viewRulesStyleElement(string $blade): array
{
    return viewRulesMatches(viewRulesStripBladeComments($blade), '/<style\b/i');
}

/**
 * (9) x-bind:style・:style（Blade の部品の :style と ::style も）の値が名前でない物。
 * 字の値（'color: red' や $式）は style 属性になり CSP で止まる。名前は public/js の Alpine.data の物だけにする。
 */
function viewRulesBoundStyle(string $blade): array
{
    return viewRulesNotName($blade, '(?<![\w:.@-])(?:x-bind:|::?)style');
}

/** (10) インラインの事件の属性（onclick= など。CSP で止まる。x-on: を使う） */
function viewRulesInlineHandler(string $blade): array
{
    return viewRulesMatches(viewRulesStripBladeComments($blade), '/(?<![\w:.@-])on[a-z]+\s*=/i');
}

/** (11) javascript: の URL（href・src・action・formaction と、その x-bind） */
function viewRulesJavascriptUrl(string $blade): array
{
    return viewRulesMatches(viewRulesStripBladeComments($blade), '/(?<![\w-])(?:href|src|action|formaction)\s*=\s*["\'\s]*javascript\s*:/i');
}

/** (12) Blade の部品の :x-data="$式"・x-bind:x-data（x-data は書いた名前だけにする） */
function viewRulesBoundXData(string $blade): array
{
    return viewRulesMatches(viewRulesStripBladeComments($blade), '/(?<![\w:.-])(?:x-bind:|::?)x-data(?![\w-])/i');
}

/** (6) ダークの指定 */
function viewRulesDark(string $source): array
{
    return viewRulesMatches(viewRulesStripCssComments(viewRulesStripBladeComments($source)), '/prefers-color-scheme\s*:\s*dark/i');
}

/**
 * 色の値が灰か。var(--…) は CSS の中の定義をたどる（定義が 2 つ以上あれば、どれか 1 つでも灰なら灰）。
 *
 * @param  array<string, list<string>>  $vars  カスタムプロパティの名前（-- を除く）→ 値
 * @param  array<string, true>  $seen  たどった名前（輪になった定義で止まらないように）
 */
function viewRulesIsGray(string $value, array $vars, array $seen = []): bool
{
    $value = strtolower($value);

    // DADS の灰（--gray-900 だけは字の色）
    if (preg_match_all('/--gray-(\d+)/', $value, $grays) > 0) {
        foreach ($grays[1] as $step) {
            if ($step !== '900') {
                return true;
            }
        }
    }

    preg_match_all('/var\(\s*--([\w-]+)/', $value, $refs);

    foreach ($refs[1] as $name) {
        if (str_starts_with($name, 'gray-') || isset($seen[$name])) {
            continue;
        }

        foreach ($vars[$name] ?? [] as $definition) {
            if (viewRulesIsGray($definition, $vars, $seen + [$name => true])) {
                return true;
            }
        }
    }

    // var(...) の名前の部分を外してから、値そのものの色を見る
    $literal = (string) preg_replace('/var\(\s*--[\w-]+/', 'var(', $value);

    // #rgb・#rgba・#rrggbb・#rrggbbaa で、3 つの色が同じ（白・黒・--gray-900 の色で、透けていない物を除く）
    if (preg_match_all('/#([0-9a-f]{3,8})\b/', $literal, $hexes) > 0) {
        foreach ($hexes[1] as $hex) {
            if (! in_array(strlen($hex), [3, 4, 6, 8], true)) {
                continue;
            }

            $full = strlen($hex) <= 4 ? implode('', array_map(fn (string $c): string => $c.$c, str_split($hex))) : $hex;
            [$r, $g, $b] = [substr($full, 0, 2), substr($full, 2, 2), substr($full, 4, 2)];
            $alpha = strlen($full) === 8 ? substr($full, 6, 2) : 'ff';

            if ($r === $g && $g === $b && ($alpha !== 'ff' || ! in_array($r.$g.$b, VIEW_RULES_NOT_GRAY_HEX, true))) {
                return true;
            }
        }
    }

    // rgb()・rgba() で、3 つの色が同じ（白・黒・--gray-900 の色で、透けていない物を除く）
    if (preg_match_all('/rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)(?:[\s,\/]+([\d.]+%?))?\s*\)/', $literal, $rgbs, PREG_SET_ORDER) > 0) {
        foreach ($rgbs as $rgb) {
            [$r, $g, $b] = [(int) $rgb[1], (int) $rgb[2], (int) $rgb[3]];
            $alpha = $rgb[4] ?? '';
            $opaque = $alpha === '' || $alpha === '1' || $alpha === '100%';

            if ($r === $g && $g === $b && (! $opaque || ! in_array($r, [0x1A, 0, 255], true))) {
                return true;
            }
        }
    }

    return preg_match('/(?<![\w-])('.implode('|', VIEW_RULES_GRAY_NAMES).')(?![\w-])/', $literal) === 1;
}

/** (7) color: に灰を使う所 */
function viewRulesGrayText(string $css): array
{
    $source = viewRulesStripCssComments($css);

    /** @var array<string, list<string>> $vars */
    $vars = [];
    preg_match_all('/(?<![\w-])--([\w-]+)\s*:\s*([^;}]+)/', $source, $definitions, PREG_SET_ORDER);

    foreach ($definitions as $definition) {
        $vars[$definition[1]][] = trim($definition[2]);
    }

    preg_match_all('/(?<![\w-])color\s*:\s*([^;}]+)/i', $source, $matches, PREG_OFFSET_CAPTURE);

    $found = [];

    foreach ($matches[0] as $i => [$text, $offset]) {
        if (viewRulesIsGray($matches[1][$i][0], $vars)) {
            $found[] = viewRulesLine($source, $offset).': '.trim($text);
        }
    }

    return $found;
}

/**
 * ファイルごとに check を当て、違反を「パス:行: 字」の一覧で返す。
 *
 * @param  list<string>  $files
 * @param  callable(string): list<string>  $check
 * @param  list<string>  $allowed  当たってよいファイル
 * @return list<string>
 */
function viewRulesViolations(array $files, callable $check, array $allowed = []): array
{
    $violations = [];

    foreach ($files as $file) {
        if (in_array($file, $allowed, true)) {
            continue;
        }

        foreach ($check((string) file_get_contents(viewRulesRoot().'/'.$file)) as $hit) {
            $violations[] = $file.':'.$hit;
        }
    }

    return $violations;
}

/** @return list<string> */
function viewRulesBlade(): array
{
    return viewRulesFiles('resources/views', '.blade.php');
}

/** @return list<string> */
function viewRulesCss(): array
{
    return viewRulesFiles('public/css', '.css');
}

/** @return list<string> */
function viewRulesJs(): array
{
    return viewRulesFiles('public/js', '.js', ['public/js/vendor']);
}

describe('画面のファイル', function (): void {
    it('見るファイルがある', function (): void {
        expect(viewRulesBlade())->toContain('resources/views/layouts/app.blade.php')
            ->and(viewRulesCss())->toContain('public/css/base.css', 'public/css/components.css', 'public/css/screens.css')
            ->and(viewRulesJs())->toContain('public/js/app.js', 'public/js/menu-sort.js', 'public/js/order.js')
            ->and(viewRulesJs())->each->not->toStartWith('public/js/vendor/');
    });

    it('(1) Livewire の wire: を使わない', function (): void {
        expect(viewRulesViolations(viewRulesBlade(), viewRulesWire(...)))->toBe([]);
    });

    it('(2) fetch( は許したファイルの外で使わない', function (): void {
        expect(viewRulesViolations([...viewRulesBlade(), ...viewRulesJs()], viewRulesFetch(...), VIEW_RULES_FETCH_ALLOWED))->toBe([]);
    });

    it('(2) 許したファイルの中でも fetch( は 1 か所だけ（完了画面の読み直しと、メニューの並び順の保存）', function (): void {
        foreach (VIEW_RULES_FETCH_ALLOWED as $file) {
            expect(viewRulesFetch((string) file_get_contents(viewRulesRoot().'/'.$file)))->toHaveCount(1, $file);
        }

        expect(VIEW_RULES_FETCH_ALLOWED)->toBe(['public/js/order.js', 'public/js/menu-sort.js']);
    });

    it('(3) x-data には名前だけを書く', function (): void {
        expect(viewRulesViolations(viewRulesBlade(), viewRulesXData(...)))->toBe([]);
    });

    it('(4) インラインの <script> を書かない', function (): void {
        expect(viewRulesViolations(viewRulesBlade(), viewRulesInlineScript(...)))->toBe([]);
    });

    it('(5) style 属性を書かない', function (): void {
        expect(viewRulesViolations(viewRulesBlade(), viewRulesStyleAttribute(...)))->toBe([]);
    });

    it('(6) ダークの指定を書かない', function (): void {
        expect(viewRulesViolations([...viewRulesBlade(), ...viewRulesCss()], viewRulesDark(...)))->toBe([]);
    });

    it('(7) 字の色に灰を使わない', function (): void {
        expect(viewRulesViolations(viewRulesCss(), viewRulesGrayText(...)))->toBe([]);
    });

    it('(8) <style> の要素を書かない', function (): void {
        expect(viewRulesViolations(viewRulesBlade(), viewRulesStyleElement(...)))->toBe([]);
    });

    it('(9) x-bind:style・:style に字の値を書かない', function (): void {
        expect(viewRulesViolations(viewRulesBlade(), viewRulesBoundStyle(...)))->toBe([]);
    });

    it('(10) インラインの事件の属性（on…=）を書かない', function (): void {
        expect(viewRulesViolations(viewRulesBlade(), viewRulesInlineHandler(...)))->toBe([]);
    });

    it('(11) javascript: の URL を書かない', function (): void {
        expect(viewRulesViolations(viewRulesBlade(), viewRulesJavascriptUrl(...)))->toBe([]);
    });

    it('(12) x-data を式で渡さない（:x-data・x-bind:x-data）', function (): void {
        expect(viewRulesViolations(viewRulesBlade(), viewRulesBoundXData(...)))->toBe([]);
    });
});

/*
| 見分けの関数が違反を見落とさないこと（決まりを破った字を渡すと当たる）と、正しい書き方に当たらないこと。
*/
describe('見分けの関数', function (): void {
    it('(1) wire: に当たり、注釈の中には当たらない', function (): void {
        expect(viewRulesWire("<div>\n<input wire:model=\"name\">"))->toBe(['2: wire:'])
            ->and(viewRulesWire('{{-- wire: は使わない --}}<input name="wire">'))->toBe([]);
    });

    it('(2) fetch( に当たり、似た名前と注釈には当たらない', function (string $source, int $count): void {
        expect(viewRulesFetch($source))->toHaveCount($count);
    })->with([
        'JS' => ["const r = await fetch('/x');", 1],
        '空白を挟む' => ['window.fetch (url)', 1],
        'Blade' => ['<button x-on:click="fetch(\'/x\')">', 1],
        '似た名前' => ['prefetch(url); refetch(); this.fetchNow()', 0],
        'JS の注釈' => ['/* fetch( は使わない */', 0],
    ]);

    it('(3) x-data の値が名前でなければ当たる', function (string $source): void {
        expect(viewRulesXData($source))->toHaveCount(1);
    })->with([
        'オブジェクト' => ['<div x-data="{ open: false }">'],
        '呼び出し' => ['<div x-data="actionForm()">'],
        '値が無い' => ['<div x-data>'],
        '空' => ['<div x-data="">'],
        'Blade で作る' => ['<div x-data="{{ $name }}">'],
        '一重の引用符' => ["<div x-data='{ a: 1 }'>"],
    ]);

    it('(3) x-data の値が名前だけなら当たらない', function (): void {
        expect(viewRulesXData('<form x-data="actionForm" x-on:submit="submit"><div x-data=\'confirmTwice\'>'))->toBe([]);
    });

    it('(4) src の無い <script> に当たり、src のある物には当たらない', function (): void {
        expect(viewRulesInlineScript("<script>alert(1)</script>\n<SCRIPT type=\"module\">x()</SCRIPT>"))->toBe(['1: <script>', '2: <SCRIPT type="module">'])
            ->and(viewRulesInlineScript('<script data-src="x">y()</script>'))->toHaveCount(1)
            ->and(viewRulesInlineScript('<script src="{{ \App\Support\Assets::url(\'js/app.js\') }}" defer></script>'))->toBe([]);
    });

    it('(5) style 属性と @style に当たり、クラスや x-bind には当たらない', function (string $source, int $count): void {
        expect(viewRulesStyleAttribute($source))->toHaveCount($count);
    })->with([
        '属性' => ['<p style="color:red">', 1],
        '大文字と空白' => ['<p STYLE = "x">', 1],
        'Blade の @style' => ["<p @style(['color: red'])>", 1],
        'クラス' => ['<p class="style">', 0],
        'data 属性' => ['<p data-style="x">', 0],
        '注釈' => ['{{-- style="x" を書かない --}}', 0],
    ]);

    it('(6) ダークの指定に当たり、ライトと注釈には当たらない', function (): void {
        expect(viewRulesDark('@media (prefers-color-scheme: dark) { body { color: #fff } }'))->toHaveCount(1)
            ->and(viewRulesDark('@media (PREFERS-COLOR-SCHEME:DARK) {}'))->toHaveCount(1)
            ->and(viewRulesDark('@media (prefers-color-scheme: light) {} /* prefers-color-scheme: dark を書かない */'))->toBe([]);
    });

    it('(7) 字の色の灰に当たる', function (string $css): void {
        expect(viewRulesGrayText($css))->toHaveCount(1);
    })->with([
        'DADS の灰' => ['.a { color: var(--gray-600); }'],
        '役割の名前を通した灰' => [':root { --text-2: var(--gray-536); } .a { color: var(--text-2); }'],
        '2 段の名前を通した灰' => [':root { --x: #767676; --text-3: var(--x); } .a { color: var(--text-3) }'],
        '定義の 1 つが灰' => [':root { --t: var(--gray-900); } .x { --t: #999; } .a { color: var(--t); }'],
        '代わりの値が灰' => ['.a { color: var(--nope, #666); }'],
        '3 桁の灰' => ['.a { color: #666; }'],
        '6 桁の灰' => ['.a{color:#4D4D4D}'],
        '透けた黒' => ['.a { color: #1a1a1a80; }'],
        'rgb の灰' => ['.a { color: rgb(102, 102, 102); }'],
        '透けた rgba の黒' => ['.a { color: rgba(0, 0, 0, .6); }'],
        '名前の灰' => ['.a { color: Gray; }'],
    ]);

    it('(7) 灰でない字の色と、字でない所の灰には当たらない', function (): void {
        $css = ':root { --gray-600: #666666; --text-1: var(--gray-900); --line-strong: var(--gray-600); --ink: #6b4f1d; }'
            .' body { color: var(--text-1); } .a { color: #1a1a1a; } .b { color: var(--white); } .c { color: #000; }'
            .' .d { color: currentColor; } .e { color: inherit; } .f { color: var(--ink); } .g { color: rgb(26 26 26); }'
            .' .h { border-color: var(--gray-600); background-color: #666; border: 1px solid var(--line-strong); }'
            .' /* color: #666 は使わない */';

        expect(viewRulesGrayText($css))->toBe([]);
    });

    it('(7) 輪になった定義で止まらない', function (): void {
        expect(viewRulesGrayText(':root { --a: var(--b); --b: var(--a); } .x { color: var(--a); }'))->toBe([]);
    });

    it('(8) <style> の要素に当たり、style の名の付く物と注釈には当たらない', function (string $source, int $count): void {
        expect(viewRulesStyleElement($source))->toHaveCount($count);
    })->with([
        '要素' => ['<style>.a { color: red }</style>', 1],
        '大文字と属性' => ['<STYLE media="print">', 1],
        'link' => ['<link rel="stylesheet" href="/css/base.css">', 0],
        '似た名前の要素' => ['<styled-box>', 0],
        '注釈' => ['{{-- <style> を書かない --}}', 0],
    ]);

    it('(9) x-bind:style・:style の字の値に当たり、名前には当たらない', function (string $source, int $count): void {
        expect(viewRulesBoundStyle($source))->toHaveCount($count);
    })->with([
        'x-bind の字' => ['<p x-bind:style="\'color: red\'">', 1],
        '短い形のオブジェクト' => ['<p :style="{ color: \'red\' }">', 1],
        'Blade の部品の $式' => ['<x-button :style="$style">', 1],
        'Blade の ::style' => ['<p ::style="\'width: 1px\'">', 1],
        '一重の引用符' => ["<p x-bind:style='a + b'>", 1],
        '名前' => ['<p x-bind:style="barStyle">', 0],
        'x-bind:class' => ['<p x-bind:class="busyClass" :class="stateClass">', 0],
        '注釈' => ['{{-- :style="\'x\'" を書かない --}}', 0],
    ]);

    it('(10) on…= に当たり、x-on: と似た名前には当たらない', function (string $source, int $count): void {
        expect(viewRulesInlineHandler($source))->toHaveCount($count);
    })->with([
        'onclick' => ['<button onclick="go()">', 1],
        '大文字と空白' => ['<img ONERROR = "x()">', 1],
        '一重の引用符' => ["<form onsubmit='return false'>", 1],
        '2 つ' => ['<a onmouseover="a()" onfocus="b()">', 2],
        'x-on' => ['<button x-on:click="press" @click="press">', 0],
        'data 属性' => ['<p data-onclick="x" data-on="y">', 0],
        '似た名前' => ['<p class="button" content="x" lang="ja">', 0],
        '注釈' => ['{{-- onclick= を書かない --}}', 0],
    ]);

    it('(11) javascript: の URL に当たり、普通の URL には当たらない', function (string $source, int $count): void {
        expect(viewRulesJavascriptUrl($source))->toHaveCount($count);
    })->with([
        'href' => ['<a href="javascript:void(0)">', 1],
        '大文字と空白' => ['<a HREF = " JavaScript:go()">', 1],
        'x-bind の字' => ['<a x-bind:href="\'javascript:go()\'">', 1],
        'form の action' => ['<form action="javascript:x">', 1],
        'button の formaction' => ['<button formaction=\'javascript:x\'>', 1],
        '普通の URL' => ['<a href="/kitchen/javascript">', 0],
        'data 属性' => ['<a data-href="javascript:x">', 0],
        '注釈' => ['{{-- href="javascript:" を書かない --}}', 0],
    ]);

    it('(12) :x-data と x-bind:x-data に当たり、書いた名前の x-data には当たらない', function (string $source, int $count): void {
        expect(viewRulesBoundXData($source))->toHaveCount($count);
    })->with([
        'Blade の部品の $式' => ['<x-action-form :x-data="$name">', 1],
        'Blade の ::x-data' => ['<div ::x-data="name">', 1],
        'x-bind' => ['<div x-bind:x-data="name">', 1],
        '名前' => ['<div x-data="actionForm">', 0],
        'data 属性' => ['<div data-x-data="x">', 0],
        '注釈' => ['{{-- :x-data は使わない --}}', 0],
    ]);

    it('違反の場所はパスと行で出し、許したファイルを外す', function (): void {
        $files = ['resources/views/layouts/app.blade.php'];
        $always = fn (string $source): array => ['3: x'];

        expect(viewRulesViolations($files, $always))->toBe(['resources/views/layouts/app.blade.php:3: x'])
            ->and(viewRulesViolations($files, $always, $files))->toBe([]);
    });
});
