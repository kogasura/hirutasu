<?php

declare(strict_types=1);

namespace App\Support\RuleData;

use App\Support\Database\UnscopedAccess;
use Illuminate\Support\Facades\DB;

/**
 * 属性を付けた Support のクラスでも、エラーにしない（試験の見本・走らせない）。
 */
#[UnscopedAccess('試験の見本。店の持ち物を引かない。')]
final class AllowedSupport
{
    public function run(): void
    {
        DB::statement('select 1');
    }
}
