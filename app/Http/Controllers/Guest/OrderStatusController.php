<?php

declare(strict_types=1);

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Http\Resources\Guest\OrderStatusResource;
use App\Services\Guest\GuestOrderView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * 注文者の完了画面（G-02・/g/order/{token}・設計書 §13-2・§6-3 G-4）と、その読み直しの JSON（/g/order/{token}/status・§13-3）。
 * ログインを見ない。レート制限（IP → 完了画面のトークン）は route の middleware が、表を引く前に掛ける。
 * 開けないトークンは、理由を出し分けず一律 404（D-42・GuestOrderView）。
 * この PR は状態の部分（見本の o1〜o7）。承諾の通知と領収書は M3 の計画 PR-10b、取消は PR-12。
 * URL に完了画面のトークンが載るので、公開の前も後も X-Robots-Tag: noindex を付け、検索の索引に入れない（設計書 §9-10）。
 */
final class OrderStatusController extends Controller
{
    public function show(#[\SensitiveParameter] string $token, GuestOrderView $view): Response
    {
        $order = $view->find($token);

        if ($order === null) {
            abort(404);
        }

        return response()->view('g.order', [
            ...$view->present($order),
            'launched' => config('hirutasu.launched') === true,
            'token' => $token,
        ])->header('X-Robots-Tag', 'noindex');
    }

    public function status(#[\SensitiveParameter] string $token, GuestOrderView $view): JsonResponse
    {
        $order = $view->find($token);

        if ($order === null) {
            abort(404);
        }

        return (new OrderStatusResource($order))->response()->header('X-Robots-Tag', 'noindex');
    }
}
