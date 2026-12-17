<?php

declare(strict_types=1);

namespace App\Domain\Site;

use OverflowException;

/**
 * 受取番号の頭に付ける、現場 × 店の記号（設計書 §10-3・D-80）。「A-0123」の A。
 * 袋に手で書いて読むので、数字やほかの字と見間違えやすい I・O・Q・S・Z・B を使わない。
 */
final class ReceiptCode
{
    /** 配る順。はじめの 10 字は特に読み分けやすい字 */
    private const string LETTERS = 'ACFHKMRTXYDEGJLNPUVW';

    /**
     * まだ使っていない記号のうち、いちばん先の物。1 文字を使い切ったら 2 文字（AA・AC…）にする。
     *
     * @param  list<string>  $used  同じ店か同じ現場で、もう配った記号（止めた QR の物も入れる）
     */
    public static function next(array $used): string
    {
        $letters = str_split(self::LETTERS);

        foreach (['', ...$letters] as $first) {
            foreach ($letters as $second) {
                if (! in_array($first.$second, $used, true)) {
                    return $first.$second;
                }
            }
        }

        throw new OverflowException('受取番号の記号を使い切りました');
    }
}
