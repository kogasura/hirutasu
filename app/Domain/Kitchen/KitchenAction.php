<?php

declare(strict_types=1);

namespace App\Domain\Kitchen;

/**
 * 店の状態を変える操作（設計書 §5-3・K-2・O-6）。
 * 公開を出す・外す（K-16）は状態を変えないので、ここに入れない。
 */
enum KitchenAction
{
    /** オーナーが「お店を始める」。 */
    case Submit;

    /** 運営者が店を止める。 */
    case Suspend;

    /** 運営者が止めた店を再開する。 */
    case Resume;
}
