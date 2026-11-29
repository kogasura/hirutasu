<?php

declare(strict_types=1);

/*
| 既定の guard は kitchen。運営者の画面が既定の guard に頼ると、オーナーのログインで通ってしまう。
| そこで routes と app の中では、guard を名指しして auth を使う（Auth::guard('operator')・auth('kitchen')・'auth:kitchen'）。
| ファイルを読んで、名指しの無い使い方（Auth::user()・auth()->user()・'auth' の middleware）を数える。注釈は外して見る。
*/

/** 名指しの無い auth の使い方 */
const DEFAULT_GUARD_PATTERNS = [
    // Auth::guard( 以外の Auth の facade（Auth::user()・Auth::id()・Auth::check() など）
    '/\bAuth::(?!guard\s*\()/',
    // 引数の無い auth()
    '/(?<![\w$>:])auth\(\s*\)/',
    // guard の無い middleware の名前
    '/([\'"])auth\1/',
];

/**
 * PHP のソースから、名指しの無い auth の使い方がある行を返す（注釈は外す）。
 *
 * @return list<string> 「行の番号: 行」
 */
function defaultGuardFindings(string $source): array
{
    $code = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            // 行の番号がずれないように、改行だけを残す
            $code .= str_repeat("\n", substr_count($token[1], "\n"));

            continue;
        }

        $code .= is_array($token) ? $token[1] : $token;
    }

    $findings = [];

    foreach (explode("\n", $code) as $index => $line) {
        foreach (DEFAULT_GUARD_PATTERNS as $pattern) {
            if (preg_match($pattern, $line) === 1) {
                $findings[] = ($index + 1).': '.trim($line);

                break;
            }
        }
    }

    return $findings;
}

/**
 * @return list<string> 根からの相対パス
 */
function defaultGuardPhpFiles(string $dir): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir), FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = substr($file->getPathname(), strlen(base_path()) + 1);
        }
    }

    sort($files);

    return $files;
}

it('既定の guard は kitchen', function (): void {
    expect(config('auth.defaults.guard'))->toBe('kitchen');
});

it('routes と app の中に、guard を名指ししない auth の使い方が 0 件', function (): void {
    $files = [...defaultGuardPhpFiles('routes'), ...defaultGuardPhpFiles('app')];
    $findings = [];

    foreach ($files as $file) {
        foreach (defaultGuardFindings((string) file_get_contents(base_path($file))) as $finding) {
            $findings[] = "{$file}:{$finding}";
        }
    }

    expect($files)->toContain('routes/web.php');
    expect($findings)->toBe([]);
});

it('名指しの無い使い方（:dataset）を見つける', function (string $code): void {
    expect(defaultGuardFindings("<?php\n{$code}\n"))->toHaveCount(1);
})->with([
    'Auth::user()' => ['$user = Auth::user();'],
    'Auth::id()' => ['$id = Auth::id();'],
    'Auth::check()' => ['if (Auth::check()) {}'],
    '完全な名前の Auth::user()' => ['\Illuminate\Support\Facades\Auth::user();'],
    'auth()->user()' => ['$user = auth()->user();'],
    'auth()->id()' => ['$id = auth( )->id();'],
    "'auth' の middleware" => ["Route::middleware('auth')->group(fn () => null);"],
    '配列の中の "auth"' => ['Route::middleware(["web", "auth"]);'],
]);

it('名指しした使い方と注釈（:dataset）は数えない', function (string $code): void {
    expect(defaultGuardFindings("<?php\n{$code}\n"))->toBe([]);
})->with([
    'Auth::guard()' => ["Auth::guard('operator')->user();"],
    'auth(guard)' => ["auth('kitchen')->user();"],
    "'auth:kitchen' の middleware" => ["Route::middleware('auth:kitchen');"],
    'config の鍵' => ["config('auth.defaults.guard');"],
    'use 文' => ['use Illuminate\Support\Facades\Auth;'],
    '1 行の注釈' => ['// Auth::user() は使わない'],
    '囲みの注釈' => ["/**\n * auth()->user() と 'auth' は使わない\n */"],
    '似た名前の関数' => ['$this->auth(); oauth();'],
]);
