<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Domain\Order\ReceiptNumber;
use App\Mail\Guest\OrderPaidMail;
use App\Models\Order;
use App\Services\Guest\GuestOrderView;
use App\Support\Stripe\Dto\PayerContact;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * 注文完了のメールを注文者へ積む（設計書 §12-2・D-79）。PAID にした tx を閉じた後に、1 回だけ呼ぶ。
 * メールは注文の添え物なので、積めなくても例外を外へ出さない（支払いの記録も Webhook の返事も変えない）。
 */
final class OrderPaidMailer
{
    public function __construct(private readonly GuestOrderView $view) {}

    public function queue(Order $order, PayerContact $payer): void
    {
        try {
            $shown = $this->view->present($order);

            Mail::to($payer->email)->queue(new OrderPaidMail(
                receiptNumber: ReceiptNumber::format((int) $order->receipt_no),
                serviceDate: $shown['serviceDate'],
                siteName: $shown['siteName'],
                kitchenName: $shown['kitchenName'],
                lines: $shown['lines'],
                amount: $order->amount,
                cancelUntil: $shown['cancelUntil'],
                orderUrl: $payer->orderUrl,
                trial: ! $order->livemode,
                cancelable: $shown['cancelable'],
            ));
        } catch (Throwable $e) {
            // 例外の文には宛先や積もうとした中身が入ることがあるので、種類だけを残す
            Log::critical('注文完了のメールをキューに積めませんでした。', ['order_id' => $order->id, 'exception' => $e::class]);
        }
    }
}
