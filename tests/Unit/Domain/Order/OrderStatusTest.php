<?php

declare(strict_types=1);

use App\Domain\Order\CaptureStatus;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\RefundStatus;

// 注文と返金の状態の値を固める（設計書 §10-3 の CHECK）。アプリは起こさない。

it('注文の状態の値は 4 つで、この並びの文字列', function (): void {
    // orders の CHECK（後の PR で作る）と同じ: status IN ('PENDING','PAID','CANCELED','EXPIRED')
    expect(array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::cases()))
        ->toBe(['PENDING', 'PAID', 'CANCELED', 'EXPIRED']);
});

it('返金の状態の値は 3 つで、この並びの文字列', function (): void {
    // orders の CHECK（後の PR で作る）と同じ: refund_status IN ('PENDING','SUCCEEDED','FAILED')
    expect(array_map(fn (RefundStatus $status): string => $status->value, RefundStatus::cases()))
        ->toBe(['PENDING', 'SUCCEEDED', 'FAILED']);
});

it('仮押さえと確定の状態の値は 5 つで、この並びの文字列', function (): void {
    // orders の CHECK と同じ
    expect(array_map(fn (CaptureStatus $status): string => $status->value, CaptureStatus::cases()))
        ->toBe(['AUTHORIZED', 'CAPTURED', 'CAPTURE_FAILED', 'RELEASING', 'RELEASED']);
});
