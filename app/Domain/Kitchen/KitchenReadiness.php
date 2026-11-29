<?php

declare(strict_types=1);

namespace App\Domain\Kitchen;

use App\Domain\Text\JpText;

/**
 * 「お店を始める」を押せるかを見る（設計書 §6-2 K-2・Q-21・D-25）。
 * 店名・電話・発注の知らせの宛先・品目 1 つ以上がそろえば押せる。
 * 前後の空白は JpText::trim で落とす。保存の側（後の FormRequest）も同じ JpText::trim を使う。
 */
final class KitchenReadiness
{
    public function check(KitchenReadinessInput $in): ReadinessResult
    {
        $ok = [
            ReadinessItem::Name->name => ! JpText::isBlank($in->name),
            ReadinessItem::Phone->name => self::isPhone($in->phone),
            ReadinessItem::NotifyEmail->name => self::isEmail($in->notifyEmail),
            ReadinessItem::MenuItem->name => $in->menuItemCount >= 1,
        ];

        // 並びは ReadinessItem の宣言の順（画面の「そろえるもの」の順）。
        return new ReadinessResult(array_values(array_filter(
            ReadinessItem::cases(),
            fn (ReadinessItem $item): bool => ! $ok[$item->name],
        )));
    }

    /**
     * 日本の番号として、0 で始まり、半角の数字とハイフンだけで、数字が 10〜11 桁かを見る。
     * ハイフンは数字の間だけ。前後に置かず、続けない。
     */
    private static function isPhone(?string $phone): bool
    {
        $phone = JpText::trim($phone ?? '');

        if (preg_match('/\A0[0-9]+(?:-[0-9]+)*\z/', $phone) !== 1) {
            return false;
        }

        $digits = strlen(str_replace('-', '', $phone));

        return $digits >= 10 && $digits <= 11;
    }

    /**
     * 宛先がメールの形かを見る（FILTER_VALIDATE_EMAIL）。
     * 後のお店の情報の FormRequest は、同じ判定の 'email:filter' を使う。
     */
    private static function isEmail(string $email): bool
    {
        return filter_var(JpText::trim($email), FILTER_VALIDATE_EMAIL) !== false;
    }
}
