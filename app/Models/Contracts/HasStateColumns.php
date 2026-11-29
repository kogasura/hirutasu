<?php

declare(strict_types=1);

namespace App\Models\Contracts;

/**
 * 状態の列を持つモデルの印（設計書 §11-2 の 7）。
 * このモデルの Eloquent Builder で一括の書き換え（update・upsert・insert など）を呼ぶと、
 * Larastan の独自ルール（phpstan/rules/StateColumnBulkWriteRule.php）がエラーにする。
 */
interface HasStateColumns
{
    /**
     * 決まった所でしか書き換えない列の名前（小文字の列名）。
     *
     * @return list<string>
     */
    public function stateColumns(): array;
}
