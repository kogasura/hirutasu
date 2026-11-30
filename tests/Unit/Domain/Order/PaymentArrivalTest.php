<?php

declare(strict_types=1);

use App\Domain\Order\OrderStatus;
use App\Domain\Order\PaymentArrival;

// 支払いが届いたときの判定の表を、全部の組で固める（設計書 §5-3・§12-1）。アプリは起こさない。

$pay = PaymentArrival::MarkPaid;
$refund = PaymentArrival::CancelAndRefund;
$keep = PaymentArrival::Keep;

// 4 つの状態 × 日が OPEN か × 店が止められているか（16 組）。キーは「状態 / OPEN か / 止められているか」。
$expected = [
    'PENDING / open / active' => $pay,
    'PENDING / open / suspended' => $refund,
    'PENDING / closed / active' => $refund,
    'PENDING / closed / suspended' => $refund,
    'PAID / open / active' => $keep,
    'PAID / open / suspended' => $keep,
    'PAID / closed / active' => $keep,
    'PAID / closed / suspended' => $keep,
    'CANCELED / open / active' => $refund,
    'CANCELED / open / suspended' => $refund,
    'CANCELED / closed / active' => $refund,
    'CANCELED / closed / suspended' => $refund,
    'EXPIRED / open / active' => $pay,
    'EXPIRED / open / suspended' => $refund,
    'EXPIRED / closed / active' => $refund,
    'EXPIRED / closed / suspended' => $refund,
];

$combinations = [];
foreach (OrderStatus::cases() as $status) {
    foreach ([true, false] as $dayIsOpen) {
        foreach ([false, true] as $kitchenSuspended) {
            $key = $status->value.' / '.($dayIsOpen ? 'open' : 'closed').' / '.($kitchenSuspended ? 'suspended' : 'active');
            $combinations[$key] = [$status, $dayIsOpen, $kitchenSuspended, $expected[$key]];
        }
    }
}

dataset('all arrivals', $combinations);

it('表は全部の組を持つ', function () use ($combinations, $expected): void {
    expect(array_keys($combinations))->toEqualCanonicalizing(array_keys($expected))
        ->and($combinations)->toHaveCount(16);
});

it('decide は表のとおりに決める', function (OrderStatus $status, bool $dayIsOpen, bool $kitchenSuspended, PaymentArrival $outcome): void {
    expect(PaymentArrival::decide($status, $dayIsOpen, $kitchenSuspended))->toBe($outcome);
})->with('all arrivals');

it('CANCELED は日が OPEN で店が動いていても PAID に戻さない', function (): void {
    expect(PaymentArrival::decide(OrderStatus::Canceled, true, false))->not->toBe(PaymentArrival::MarkPaid);
});
