<?php

declare(strict_types=1);

namespace App\Services\RuleData;

use App\Models\User;
use App\Support\Database\UnscopedAccess;
use Illuminate\Support\Facades\DB;

/**
 * 属性を付けた Services のクラスでは、禁止した形もエラーにしない（試験の見本・走らせない）。
 */
#[UnscopedAccess(reason: '試験の見本。店の持ち物を引かない。')]
final class AllowedService
{
    public function run(): void
    {
        DB::table('users');
        DB::connection()->select('select 1');
        User::query()->withoutGlobalScopes()->toBase();
        $inner = static fn () => DB::select('select 1');
    }
}

/**
 * 属性の無い Services のクラスはエラーにする。
 */
final class NoAttributeService
{
    public function run(): void
    {
        DB::table('users');
    }
}
