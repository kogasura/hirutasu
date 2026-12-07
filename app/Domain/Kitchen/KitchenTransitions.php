<?php

declare(strict_types=1);

namespace App\Domain\Kitchen;

/**
 * 店の状態の遷移の表（設計書 §5-3・§11-2 の 9）。純粋な関数だけを持つ。
 * 通るのは次の 3 つだけ。ほかは InvalidKitchenTransition。
 * - DRAFT → APPROVED（お店を始める・自動で認める）
 * - APPROVED → SUSPENDED（運営者が止める）
 * - SUSPENDED → APPROVED（運営者が再開する）
 */
final class KitchenTransitions
{
    /**
     * 「お店を始める」の行き先。
     * 確かめる仕組みを入れるときは、ここを PendingReview に変える（呼ぶ側は変えない）。
     * そのときは approvedViaFor の Submit も null に変える。
     */
    private const KitchenStatus SUBMIT_TO = KitchenStatus::Approved;

    public static function next(KitchenStatus $from, KitchenAction $action): KitchenStatus
    {
        return match (true) {
            $from === KitchenStatus::Draft && $action === KitchenAction::Submit => self::SUBMIT_TO,
            $from === KitchenStatus::Approved && $action === KitchenAction::Suspend => KitchenStatus::Suspended,
            $from === KitchenStatus::Suspended && $action === KitchenAction::Resume => KitchenStatus::Approved,
            default => throw new InvalidKitchenTransition($from, $action),
        };
    }

    /**
     * その操作で approved_via に書く値。書かない操作は null。
     */
    public static function approvedViaFor(KitchenAction $action): ?ApprovedVia
    {
        return match ($action) {
            KitchenAction::Submit => ApprovedVia::Auto,
            KitchenAction::Suspend, KitchenAction::Resume => null,
        };
    }

    /**
     * その状態で published_at を立てられるか。APPROVED の店だけ。始めたときに使う（店の側の出す・外すは D-62 で廃止）。
     */
    public static function canPublish(KitchenStatus $status): bool
    {
        return $status === KitchenStatus::Approved;
    }
}
