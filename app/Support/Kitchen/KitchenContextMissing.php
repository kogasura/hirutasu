<?php

declare(strict_types=1);

namespace App\Support\Kitchen;

use RuntimeException;

/**
 * 店の文脈が張られていないのに、店の id や店の持ち物を引こうとしたときの例外（設計書 §11-2 の 1）。
 * 何も見せない側に倒すために投げる。
 */
final class KitchenContextMissing extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('店の文脈が張られていません。');
    }
}
