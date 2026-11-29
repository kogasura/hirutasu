<?php

declare(strict_types=1);

namespace App\Domain\Kitchen;

/**
 * 「お店を始める」の判定に渡す値。
 */
final readonly class KitchenReadinessInput
{
    /**
     * @param  string  $name  店名
     * @param  string  $notifyEmail  発注の知らせの宛先
     * @param  string|null  $phone  店の電話
     * @param  int  $menuItemCount  品目の数（消していない品目）
     */
    public function __construct(
        public string $name,
        public string $notifyEmail,
        public ?string $phone,
        public int $menuItemCount,
    ) {}
}
