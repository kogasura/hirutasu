<?php

declare(strict_types=1);

namespace App\Support\Database;

use Attribute;

/**
 * scope を外す・素の SQL を書くことを許すクラスの印（設計書 §11-2 の 2）。
 * 付けてよいのは App\Services と App\Support のクラスだけ。reason に外してよい理由を書く。
 * 守りは Larastan の独自ルール（phpstan/rules/UnscopedQueryRule.php）が持つ。
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class UnscopedAccess
{
    public function __construct(public string $reason) {} // @phpstan-ignore shipmonk.deadProperty.neverRead (reason は PHPStan のルール（UnscopedQueryRule）が属性の引数として読む)
}
