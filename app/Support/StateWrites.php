<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 状態の列を書いてよい間の印（設計書 §11-2 の 7）。
 * 状態の列（HasStateColumns::stateColumns）は、run で印を立てた間しか書き換えられない。
 * 守るのはモデルの saving・delete・increment など（GuardsStateColumns）と、一括の書き換え・insert・削除（StateGuardedBuilder）。
 *
 * app の中で run を呼べるのは App\Services だけ（tests/Guard/FillableTest.php で確かめる）。
 * テストと factory は app の外なので呼んでよい。
 */
final class StateWrites
{
    /** 入れ子の深さ。0 なら印は無い */
    private static int $depth = 0;

    /**
     * 印を立てて fn を呼ぶ。終わったら（例外でも）印を 1 つ外す。入れ子でも外側の印は残る。
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public static function run(callable $fn): mixed
    {
        self::$depth++;

        try {
            return $fn();
        } finally {
            self::$depth--;
        }
    }

    public static function active(): bool
    {
        return self::$depth > 0;
    }
}
