<?php

declare(strict_types=1);

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Services\Guest\GuestOrderView;
use App\Services\Order\OrderCancellation;
use Illuminate\Http\RedirectResponse;

/**
 * 注文者の取消（G-03・POST /g/order/{token}/cancel・設計書 §6-3 G-6・§13-2・M3 の計画 PR-12）。ログインを見ない。
 * レート制限（IP → 完了画面のトークン）は route の middleware が、表を引く前に掛ける。CSRF は web の組が見る。
 * 開けないトークンは、理由を出し分けず一律 404（D-42・GuestOrderView）。
 * 注文の行はここ（tx の外）で引き、OrderCancellation が日の行 → 注文の行の順に握り直す（A-5）。
 * 結果によらず完了画面へ 303 で戻す（PRG）。取り消せたときと期限を過ぎていたときだけ、知らせを 1 回出す。
 * 二度押し（もう取り消してある）と、取り消せる注文でないときは、知らせを出さずに戻す（画面がその状態を出す）。
 */
final class OrderCancelController extends Controller
{
    /** 完了画面の知らせの名前（g/order.blade.php が見る） */
    public const string NOTICE = 'order-cancel';

    public function store(#[\SensitiveParameter] string $token, GuestOrderView $view, OrderCancellation $cancellation): RedirectResponse
    {
        $order = $view->find($token);

        if ($order === null) {
            abort(404);
        }

        $outcome = $cancellation->cancel($order);
        $back = redirect()->route('public.guest.order', ['token' => $token], 303);

        return match ($outcome) {
            OrderCancellation::CANCELED => $back->with('notice', ['for' => self::NOTICE, 'text' => '取り消しました', 'tone' => 'ok']),
            OrderCancellation::CLOSED => $back->with('notice', ['for' => self::NOTICE, 'text' => '取消の期限を過ぎたので、取り消せませんでした', 'tone' => 'alert']),
            OrderCancellation::ALREADY_CANCELED, OrderCancellation::NOT_CANCELABLE => $back,
        };
    }
}
