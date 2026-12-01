<?php

declare(strict_types=1);

namespace App\Domain\Kitchen;

/**
 * 店を認めた道（設計書 §10-3 の kitchens.approved_via）。
 * AUTO は「お店を始める」の自動の認め。OPERATOR は運営者が確かめて認めたとき。
 */
enum ApprovedVia: string
{
    case Auto = 'AUTO';
    case Operator = 'OPERATOR'; // @phpstan-ignore shipmonk.deadEnumCase (kitchens.approved_via の CHECK に入っている値。DB の行を読む cast が要る)
}
