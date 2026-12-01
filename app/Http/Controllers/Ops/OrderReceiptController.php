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
 * 注文が無いときと、領収書の無い注文（試験の注文・PAID でない）は、理由を出し分けず 404。
 */
final class OrderReceiptController extends Controller
{
    public function __invoke(#[CurrentUser('operator')] Operator $operator, string $order, OrderReceiptView $view): View
    {
        // route が数だけを通す（whereNumber）
        $receipt = $view->open($operator, (int) $order);

        if ($receipt === null) {
            abort(404);
        }

        return view('ops.orders.receipt', ['receipt' => $receipt]);
    }
}
