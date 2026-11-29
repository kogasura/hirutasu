<?php

declare(strict_types=1);

namespace App\Domain\Kitchen;

/**
 * 「お店を始める」の判定の結果。足りないものが無ければ ready。
 */
final readonly class ReadinessResult
{
    public bool $ready;

    /**
     * @param  list<ReadinessItem>  $missing  足りないもの（画面の「そろえるもの」の順）
     */
    public function __construct(
        public array $missing,
    ) {
        $this->ready = $missing === [];
    }
}
