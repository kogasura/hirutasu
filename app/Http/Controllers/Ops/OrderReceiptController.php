<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\Operator;
use App\Services\Ops\OrderReceiptView;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;

/**
 * 運営者が注文の領収書を開く（設計書 §6-1 O-22・§13-2・M3 の計画 PR-13）。開いたら監査に 1 行（OrderReceiptView）。
 * 注文が無いときと、領収書の無い注文（PAID でない・代金を確定していない）は、理由を出し分けず 404。
 * 試験の注文（livemode=false）は開き、「試験の注文です（お金は動いていません）」の印を出す（計画 A-7）。
 */
final class OrderReceiptController extends Controller
{
    public function __invoke(#[CurrentUser('operator')] Operator $operator, string $order, OrderReceiptView $view): View
    {
        // route が数だけを通す（whereNumber）
        $opened = $view->open($operator, (int) $order);

        if ($opened === null) {
            abort(404);
        }

        return view('ops.orders.receipt', $opened);
    }
}
