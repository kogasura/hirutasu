<?php

declare(strict_types=1);

namespace App\Services\RuleData;

use App\Support\Database\UnscopedAccess;
use Illuminate\Support\Facades\DB;

/**
 * reason が空の属性はエラーにし、許しもしない（試験の見本・走らせない）。
 */
#[UnscopedAccess(reason: '')]
final class EmptyReason
{
    public function run(): void
    {
        DB::table('users');
    }
}

/**
 * 空白だけの reason も空とみなす。
 */
#[UnscopedAccess(reason: '   ')]
final class BlankReason
{
    public function run(): void
    {
        DB::table('users');
    }
}

/**
 * trait に付けた空の reason も同じく見る。
 */
#[UnscopedAccess(reason: '')]
trait EmptyReasonTrait
{
    public function runInTrait(): void
    {
        DB::table('users');
    }
}
