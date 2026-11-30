<?php

declare(strict_types=1);

use App\Domain\Order\OrderStatus;
use App\Domain\Order\PaymentArrival;

// 支払いが届いたときの判定の表を、全部の組で固める（設計書 §5-3・§12-1）。アプリは起こさない。

$pay = PaymentArrival::MarkPaid;
$refund = PaymentArrival::CancelAndRefund;
$keep = PaymentArrival::Keep;

// 4 つの状態 × 日が OPEN か × 店が止められているか（16 組）。キーは「状態 / OPEN か / 止められているか」。
// 表に書くのは PAID になる組と PAID の組だけ。残りは全部、取消して返金する。
$expected = [
    'PENDING / open / active' => $pay,
    'EXPIRED / open / active' => $pay,
    'PAID / open / active' => $keep,
    'PAID / open / suspended' => $keep,
    'PAID / closed / active' => $keep,
    'PAID / closed / suspended' => $keep,
];

$combinations = [];
foreach (OrderStatus::cases() as $status) {
    foreach ([true, false] as $dayIsOpen) {
        foreach ([false, true] as $kitchenSuspended) {
            $key = $status->value.' / '.($dayIsOpen ? 'open' : 'closed').' / '.($kitchenSuspended ? 'suspended' : 'active');
            $combinations[$key] = [$status, $dayIsOpen, $kitchenSuspended, $expected[$key] ?? $refund];
        }
    }
}

dataset('all arrivals', $combinations);

it('decide は表のとおりに決める', function (OrderStatus $status, bool $dayIsOpen, bool $kitchenSuspended, PaymentArrival $outcome): void {
    expect(PaymentArrival::decide($status, $dayIsOpen, $kitchenSuspended))->toBe($outcome);
})->with('all arrivals');
