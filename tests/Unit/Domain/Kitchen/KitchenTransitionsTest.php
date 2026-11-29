<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\InvalidKitchenTransition;
use App\Domain\Kitchen\KitchenAction;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Kitchen\KitchenTransitions;

// 店の状態の遷移の表を固める（設計書 §5-3）。アプリは起こさない。

it('状態の値は 5 つで、この並びの文字列', function (): void {
    // kitchens_status_check（後の PR で作る CHECK）と同じ並び:
    // status IN ('DRAFT','PENDING_REVIEW','APPROVED','REJECTED','SUSPENDED')
    expect(array_map(fn (KitchenStatus $status): string => $status->value, KitchenStatus::cases()))
        ->toBe(['DRAFT', 'PENDING_REVIEW', 'APPROVED', 'REJECTED', 'SUSPENDED']);
});

it('approved_via の値は AUTO と OPERATOR', function (): void {
    expect(array_map(fn (ApprovedVia $via): string => $via->value, ApprovedVia::cases()))
        ->toBe(['AUTO', 'OPERATOR']);
});

// 通る組は 3 つだけ。
$allowed = [
    'DRAFT + Submit' => KitchenStatus::Approved,
    'APPROVED + Suspend' => KitchenStatus::Suspended,
    'SUSPENDED + Resume' => KitchenStatus::Approved,
];

// 5 つの状態 × 3 つの操作の全部の組。null は例外になる組。
$transitions = [];
foreach (KitchenStatus::cases() as $from) {
    foreach (KitchenAction::cases() as $action) {
        $key = $from->value.' + '.$action->name;
        $transitions[$key] = [$from, $action, $allowed[$key] ?? null];
    }
}

dataset('all transitions', $transitions);

it('next は表のとおりに進むか、例外を投げる', function (KitchenStatus $from, KitchenAction $action, ?KitchenStatus $to): void {
    if ($to !== null) {
        expect(KitchenTransitions::next($from, $action))->toBe($to);

        return;
    }

    expect(fn () => KitchenTransitions::next($from, $action))
        ->toThrow(function (InvalidKitchenTransition $e) use ($from, $action): void {
            expect($e)->toBeInstanceOf(DomainException::class)
                ->and($e->from)->toBe($from)
                ->and($e->action)->toBe($action);
        });
})->with('all transitions');

it('approvedViaFor は Submit だけ AUTO・ほかは null', function (KitchenAction $action, ?ApprovedVia $via): void {
    expect(KitchenTransitions::approvedViaFor($action))->toBe($via);
})->with([
    'Submit' => [KitchenAction::Submit, ApprovedVia::Auto],
    'Suspend' => [KitchenAction::Suspend, null],
    'Resume' => [KitchenAction::Resume, null],
]);

it('canPublish は APPROVED だけ true', function (KitchenStatus $status, bool $can): void {
    expect(KitchenTransitions::canPublish($status))->toBe($can);
})->with([
    'DRAFT' => [KitchenStatus::Draft, false],
    'PENDING_REVIEW' => [KitchenStatus::PendingReview, false],
    'APPROVED' => [KitchenStatus::Approved, true],
    'REJECTED' => [KitchenStatus::Rejected, false],
    'SUSPENDED' => [KitchenStatus::Suspended, false],
]);
