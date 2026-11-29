<?php

declare(strict_types=1);

namespace App\Domain\Menu;

/**
 * 品目の税の区分（設計書 §10-3 の menu_items.tax_category・§6-2 K-5・D-28）。
 * Reduced は飲食料品（既定）。Standard は飲食料品でないもの。
 * 値は menu_items.tax_category の CHECK と同じ。値を足すときは CHECK も作り直す。
 */
enum TaxCategory: string
{
    case Reduced = 'REDUCED';
    case Standard = 'STANDARD';
}
