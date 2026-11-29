<?php

declare(strict_types=1);

namespace App\Domain\Kitchen;

/**
 * 「お店を始める」の前にそろえるもの（設計書 §6-2 K-2・Q-21・D-25）。
 * 並びは画面の「そろえるもの」の順。配達エリアは持たない（D-38）。
 */
enum ReadinessItem: string
{
    case Name = 'name';
    case Phone = 'phone';
    case NotifyEmail = 'notify_email';
    case MenuItem = 'menu_item';
}
