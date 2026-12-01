<?php

declare(strict_types=1);

/*
| 整形の道具（tools/format/format.sh・ユーザーの決定 2026-12-01）の対象の決まりを見る。ファイルを読むだけ。
| 1. Blade で外すのは resources/views/mail/（text のメール）だけ。画面をファイルごと外さない。
|    テストが字の並びで比べる所は、ファイルの中で blade-formatter-disable〜enable で囲んで外す。
| 2. その囲みは開いたら必ず閉じる。閉じ忘れると、残りの全部が黙って --check の外になる。
*/

function formatTargetsRoot(): string
{
    return dirname(__DIR__, 2);
}

it('Blade の整形から外すのは mail/ だけで、画面をファイルごと外さない', function (): void {
    $script = (string) file_get_contents(formatTargetsRoot().'/tools/format/format.sh');

    expect(preg_match('/^blade_files="\$\(find resources\/views (.*)\)"$/m', $script, $m))->toBe(1);
    preg_match_all("/-not -path '([^']+)'/", $m[1], $excluded);

    expect($excluded[1])->toBe(['resources/views/mail/*']);
});

it('blade-formatter-disable の囲みは、開いたら同じファイルの中で閉じる', function (): void {
    $broken = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(formatTargetsRoot().'/resources/views', FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if (! str_ends_with($file->getFilename(), '.blade.php')) {
            continue;
        }

        $open = false;
        preg_match_all('/\{\{--\s*blade-formatter-(disable|enable)\s*--\}\}/', (string) file_get_contents($file->getPathname()), $marks);

        foreach ($marks[1] as $mark) {
            if ($open === ($mark === 'disable')) {
                $broken[] = $file->getPathname();

                continue 2;
            }
            $open = $mark === 'disable';
        }

        if ($open) {
            $broken[] = $file->getPathname();
        }
    }

    expect($broken)->toBe([]);
});
