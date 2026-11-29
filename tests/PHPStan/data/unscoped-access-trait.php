<?php

declare(strict_types=1);

namespace App\Services\RuleData;

use App\Http\RuleData\OutsideTrait;
use App\Support\Database\UnscopedAccess;
use Illuminate\Support\Facades\DB;

/**
 * Services の trait。属性を付けたクラスに混ぜれば許す（試験の見本・走らせない）。
 */
trait InsideTrait
{
    public function runInside(): void
    {
        DB::table('users');
    }
}

/**
 * 属性を付けたクラスに、中と外の trait を混ぜる。外の trait の中だけエラーにする。
 */
#[UnscopedAccess(reason: '試験の見本。店の持ち物を引かない。')]
final class UsesTraits
{
    use InsideTrait;
    use OutsideTrait;
}
