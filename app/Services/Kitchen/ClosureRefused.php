<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use DomainException;

/**
 * 休業日にできない日のときの例外（設計書 D-45・M3 の計画 A-17）。
 * PAID か PENDING の注文がある日は休業日にできない。date は JST の日付（'Y-m-d'）。
 */
final class ClosureRefused extends DomainException
{
    public function __construct(public readonly string $date)
    {
        parent::__construct("{$date} は注文があるので休業日にできません。");
    }
}
