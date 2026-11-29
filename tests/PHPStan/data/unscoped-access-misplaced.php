<?php

declare(strict_types=1);

namespace App\Http\RuleData;

use App\Support\Database\UnscopedAccess;
use Illuminate\Support\Facades\DB;

/**
 * Services と Support の外に付けた属性はエラーにし、許しもしない（試験の見本・走らせない）。
 */
#[UnscopedAccess(reason: '試験の見本。')]
final class MisplacedAttribute
{
    public function run(): void
    {
        DB::table('users');
    }
}
