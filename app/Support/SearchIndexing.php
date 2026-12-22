<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * 検索に載せない印（X-Robots-Tag と <meta name="robots">）を付けるかの判定。1 か所で決める（設計書 §9-10・D-49）。
 * 公開の前（hirutasu.launched が true でない）は全部の画面に付ける。
 * 公開の後も、トップ（サービスの紹介・D-102）とお店の登録の画面だけを除いて付ける（トークンの URL・ログイン・表記・エラー画面も）。
 * 成功（2xx）でない返事は、登録の route の上で起きたエラー画面でも付ける。
 * 使う所: SecurityHeaders（ヘッダ・返事の状態を渡す）と layouts.app（<meta>・エラー画面なら例外の状態を渡す）。
 */
final class SearchIndexing
{
    /** 公開の後に検索に載せてよい画面の route 名（登録はユーザーの決定 2026-12-01・トップは 2026-12-22・D-102） */
    private const array INDEXABLE_AFTER_LAUNCH = ['public.home', 'public.kitchen.signup'];

    /**
     * @param  int|null  $status  返事の HTTP の状態。分からなければ null（route だけで決める）
     */
    public static function noindex(Request $request, ?int $status = null): bool
    {
        if (config('hirutasu.launched') !== true) {
            return true;
        }

        if ($status !== null && ($status < 200 || $status >= 300)) {
            return true;
        }

        return ! $request->routeIs(...self::INDEXABLE_AFTER_LAUNCH);
    }
}
