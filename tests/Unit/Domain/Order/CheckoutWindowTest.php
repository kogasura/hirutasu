<?php

declare(strict_types=1);

use App\Domain\Order\CheckoutWindow;
use Carbon\Carbon;

// 決済画面の期限（10 分と＋21 分）を、値だけで確かめる（設計書 §6-5・D-40）。アプリは起こさない。

it('注文の期限は今から 10 分後（マイクロ秒まで）', function (): void {
    $now = new DateTimeImmutable('2026-12-06 02:55:30.123456', new DateTimeZone('UTC'));

    $hold = CheckoutWindow::holdExpiresAt($now);

    expect($hold->format('Y-m-d H:i:s.u'))->toBe('2026-12-06 03:05:30.123456')
        ->and($hold->getTimezone()->getName())->toBe('UTC');
});

it('Stripe の期限は注文の期限から 21 分後で、注文から 31 分後', function (): void {
    $now = new DateTimeImmutable('2026-12-06 02:55:30.123456', new DateTimeZone('UTC'));

    $hold = CheckoutWindow::holdExpiresAt($now);
    $stripe = CheckoutWindow::stripeExpiresAt($hold);

    expect($stripe->format('Y-m-d H:i:s.u'))->toBe('2026-12-06 03:26:30.123456')
        ->and($stripe->getTimestamp() - $now->getTimestamp())->toBe(31 * 60)
        ->and($stripe->getTimezone()->getName())->toBe('UTC');
});

it('渡した Carbon を変えない', function (): void {
    $now = Carbon::parse('2026-12-06 02:55:30', 'UTC');

    CheckoutWindow::stripeExpiresAt(CheckoutWindow::holdExpiresAt($now));

    expect($now->format('Y-m-d H:i:s'))->toBe('2026-12-06 02:55:30');
});
