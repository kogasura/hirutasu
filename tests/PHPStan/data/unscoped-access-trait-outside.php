<?php

declare(strict_types=1);

namespace App\Http\RuleData;

use Illuminate\Support\Facades\DB;

/**
 * Services と Support の外の trait。属性を付けたクラスに混ぜても許さない（試験の見本・走らせない）。
 */
trait OutsideTrait
{
    public function runOutside(): void
    {
        DB::table('users');
    }
}
