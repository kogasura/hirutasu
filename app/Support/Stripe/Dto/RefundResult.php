<?php

declare(strict_types=1);

namespace App\Support\Stripe\Dto;

/**
 * 頼んだ返金。
 */
final readonly class RefundResult
{
    /**
     * @param  string  $status  pending・requires_action・succeeded・failed・canceled
     */
    public function __construct(
        public string $id,
        public string $status,
    ) {}
}
