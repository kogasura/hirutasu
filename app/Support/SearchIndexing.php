<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * 検索に載せない印（X-Robots-Tag と <meta name="robots">）を付けるかの判定。1 か所で決める（設計書 §9-10・D-49）。
 * 公開の前（hirutasu.launched が true でない）は全部の画面に付ける。
 * 公開の後も、お店の登録の画面だけを除いて付ける（トークンの URL・トップ・ログイン・表記・エラー画面も）。
 * 使う所: SecurityHeaders（ヘッダ）と layouts.app（<meta>）。
 */
final class SearchIndexing
{
    /** 公開の後に検索に載せてよい画面の route 名（ユーザーの決定 2026-12-01） */
    private const array INDEXABLE_AFTER_LAUNCH = ['public.kitchen.signup'];

    public static function noindex(Request $request): bool
    {
        if (config('hirutasu.launched') !== true) {
            return true;
        }

        return ! $request->routeIs(...self::INDEXABLE_AFTER_LAUNCH);
    }
}
