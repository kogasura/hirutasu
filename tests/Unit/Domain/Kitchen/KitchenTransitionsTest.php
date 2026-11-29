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

// 5 つの状態 × 3 つの操作の全部の組。null は例外になる組。
$transitions = [
    'DRAFT + Submit' => [KitchenStatus::Draft, KitchenAction::Submit, KitchenStatus::Approved],
    'DRAFT + Suspend' => [KitchenStatus::Draft, KitchenAction::Suspend, null],
    'DRAFT + Resume' => [KitchenStatus::Draft, KitchenAction::Resume, null],
    'PENDING_REVIEW + Submit' => [KitchenStatus::PendingReview, KitchenAction::Submit, null],
    'PENDING_REVIEW + Suspend' => [KitchenStatus::PendingReview, KitchenAction::Suspend, null],
    'PENDING_REVIEW + Resume' => [KitchenStatus::PendingReview, KitchenAction::Resume, null],
    'APPROVED + Submit' => [KitchenStatus::Approved, KitchenAction::Submit, null],
    'APPROVED + Suspend' => [KitchenStatus::Approved, KitchenAction::Suspend, KitchenStatus::Suspended],
    'APPROVED + Resume' => [KitchenStatus::Approved, KitchenAction::Resume, null],
    'REJECTED + Submit' => [KitchenStatus::Rejected, KitchenAction::Submit, null],
    'REJECTED + Suspend' => [KitchenStatus::Rejected, KitchenAction::Suspend, null],
    'REJECTED + Resume' => [KitchenStatus::Rejected, KitchenAction::Resume, null],
    'SUSPENDED + Submit' => [KitchenStatus::Suspended, KitchenAction::Submit, null],
    'SUSPENDED + Suspend' => [KitchenStatus::Suspended, KitchenAction::Suspend, null],
    'SUSPENDED + Resume' => [KitchenStatus::Suspended, KitchenAction::Resume, KitchenStatus::Approved],
];

dataset('all transitions', $transitions);

it('表は 5 × 3 の全部の組を、ちょうど 1 回ずつ持つ', function () use ($transitions): void {
    $pairs = [];
    foreach (KitchenStatus::cases() as $status) {
        foreach (KitchenAction::cases() as $action) {
            $pairs[] = $status->value.' + '.$action->name;
        }
    }

    expect(array_keys($transitions))->toBe($pairs);
    foreach ($transitions as $key => [$from, $action]) {
        expect($key)->toBe($from->value.' + '.$action->name);
    }
});

it('next は表のとおりに進むか、例外を投げる', function (KitchenStatus $from, KitchenAction $action, ?KitchenStatus $to): void {
    if ($to !== null) {
        expect(KitchenTransitions::next($from, $action))->toBe($to);

        return;
    }

    try {
        KitchenTransitions::next($from, $action);
        $this->fail('例外が出なかった');
    } catch (InvalidKitchenTransition $e) {
        expect($e)->toBeInstanceOf(DomainException::class);
        expect($e->from)->toBe($from);
        expect($e->action)->toBe($action);
    }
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
