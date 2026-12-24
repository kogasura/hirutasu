<?php

declare(strict_types=1);

namespace App\Domain\Site;

/**
 * 現場のキャンペーンの表示（D-114）。注文者のメニューの上に出す帯の字を決める。
 * 値段の比べ（「通常 ◯ 円」など）は出さない。出すのは「いまはキャンペーン価格」という事と、終わりの日だけ。
 * 終わりの日（JST の 'Y-m-d'）は、その日まで出す。過ぎた日からは出さない。加算額とは連動しない。
 */
final class Campaign
{
    /** 帯の字 */
    private const string TEXT = 'ただいまキャンペーン価格です';

    /**
     * 帯の字と、終わりの日の添え字（「（1月31日まで）」・決めていなければ null）。出さないときは null。
     * 2 つに分けて返すのは、狭い画面で添え字を途中で折らずに、まとめて次の行へ送るため。
     *
     * @param  string|null  $endsOn  終わりの日（JST の 'Y-m-d'）。決めていなければ null
     * @param  string  $today  今日（JST の 'Y-m-d'）
     * @return array{text: string, until: string|null}|null
     */
    public static function banner(bool $on, ?string $endsOn, string $today): ?array
    {
        if (! $on || ($endsOn !== null && $endsOn < $today)) {
            return null;
        }

        return ['text' => self::TEXT, 'until' => $endsOn !== null ? '（'.self::day($endsOn).'まで）' : null];
    }

    /**
     * 'Y-m-d' を「1月31日」の形にする。
     */
    private static function day(string $date): string
    {
        [, $month, $day] = explode('-', $date);

        return (int) $month.'月'.(int) $day.'日';
    }
}
