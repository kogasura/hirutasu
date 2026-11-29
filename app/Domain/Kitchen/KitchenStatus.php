<?php

declare(strict_types=1);

namespace App\Domain\Kitchen;

/**
 * 店の状態（設計書 §5-3・§10-3）。
 * 値は kitchens.status の CHECK と同じ。値を足すときは CHECK も作り直す。
 * 当面使うのは DRAFT・APPROVED・SUSPENDED。PENDING_REVIEW・REJECTED は値だけ先に持つ。
 */
enum KitchenStatus: string
{
    case Draft = 'DRAFT';
    case PendingReview = 'PENDING_REVIEW';
    case Approved = 'APPROVED';
    case Rejected = 'REJECTED';
    case Suspended = 'SUSPENDED';
}
