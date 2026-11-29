<?php

declare(strict_types=1);

namespace App\Domain\Kitchen;

use DomainException;

/**
 * 表に無い状態の遷移を頼んだときの例外。
 */
final class InvalidKitchenTransition extends DomainException
{
    public function __construct(
        public readonly KitchenStatus $from,
        public readonly KitchenAction $action,
    ) {
        parent::__construct("店の状態 {$from->value} では {$action->name} の操作をできません。");
    }
}
