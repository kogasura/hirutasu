<?php

declare(strict_types=1);

namespace App\Domain\Seller;

/**
 * 表記での住所と電話の出し方（設計書 §10-3 の sellers.address_mode・§6-1 O-12）。
 * Shown は表記に出す。OnRequest は「請求があったら遅滞なく開示します」と書く。
 * 値は sellers.address_mode の CHECK と同じ。値を足すときは CHECK も作り直す。
 */
enum AddressMode: string
{
    case Shown = 'SHOWN';
    case OnRequest = 'ON_REQUEST';
}
