<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * public/ の CSS・JS の URL に、ファイルの更新時刻を付ける（設計書 §8・§13-3）。
 * 中身を替えると URL が変わるので、ブラウザに古い物を使わせない。
 * 例: Assets::url('css/base.css') → /css/base.css?v=1764400000
 */
final class Assets
{
    /** public/ の下の相対パスの形（英数字で始め、英数字・. _ - / だけ） */
    private const string PATH_PATTERN = '#\A[A-Za-z0-9][A-Za-z0-9._/-]*\z#';

    /**
     * public/ の下のファイルの URL（根からの形）。ファイルが無ければ ?v= を付けない。
     */
    public static function url(string $path): string
    {
        if (preg_match(self::PATH_PATTERN, $path) !== 1 || str_contains($path, '..') || str_contains($path, '//')) {
            throw new InvalidArgumentException('public/ の下の相対パスを渡してください。');
        }

        $file = public_path($path);
        $mtime = is_file($file) ? filemtime($file) : false;

        return $mtime === false ? '/'.$path : '/'.$path.'?v='.$mtime;
    }
}
