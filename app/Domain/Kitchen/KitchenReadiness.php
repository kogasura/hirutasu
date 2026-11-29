<?php

declare(strict_types=1);

namespace App\Domain\Kitchen;

/**
 * 「お店を始める」を押せるかを見る（設計書 §6-2 K-2・Q-21・D-25）。
 * 店名・電話・発注の知らせの宛先・品目 1 つ以上がそろえば押せる。
 */
final class KitchenReadiness
{
    public function check(KitchenReadinessInput $in): ReadinessResult
    {
        $missing = [];

        if (self::trim($in->name) === '') {
            $missing[] = ReadinessItem::Name;
        }

        if (! self::isPhone($in->phone)) {
            $missing[] = ReadinessItem::Phone;
        }

        if (filter_var(self::trim($in->notifyEmail), FILTER_VALIDATE_EMAIL) === false) {
            $missing[] = ReadinessItem::NotifyEmail;
        }

        if ($in->menuItemCount < 1) {
            $missing[] = ReadinessItem::MenuItem;
        }

        return new ReadinessResult($missing);
    }

    /**
     * 日本の番号として、半角の数字とハイフンだけで、数字が 10〜11 桁かを見る。
     */
    private static function isPhone(?string $phone): bool
    {
        if ($phone === null) {
            return false;
        }

        $phone = self::trim($phone);

        if (preg_match('/\A[0-9-]+\z/', $phone) !== 1) {
            return false;
        }

        $digits = strlen(str_replace('-', '', $phone));

        return $digits >= 10 && $digits <= 11;
    }

    /**
     * 前後の空白（全角の空白を含む）を落とす。
     */
    private static function trim(string $value): string
    {
        return (string) preg_replace('/\A[\s\x{3000}]+|[\s\x{3000}]+\z/u', '', $value);
    }
}
