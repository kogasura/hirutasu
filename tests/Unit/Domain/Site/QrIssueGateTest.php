<?php

declare(strict_types=1);

use App\Domain\Site\GateReason;
use App\Domain\Site\QrIssueGate;
use App\Domain\Site\QrIssueGateInput;

// QR を出す前の関門を、値だけで確かめる。アプリも DB も起こさない。

/**
 * 5 つがそろい、許可が期限内の入力に $overrides を上書きして作る。今日は 2026-11-29（JST）。
 *
 * @param  array<string, mixed>  $overrides
 */
function gateInput(array $overrides = []): QrIssueGateInput
{
    $values = array_merge([
        'launched' => true,
        'agreementVersion' => '2026-11',
        'agreementSignedAt' => new DateTimeImmutable('2026-11-01'),
        'permitNo' => '第12345号',
        'permitExpiresOn' => new DateTimeImmutable('2027-03-31'),
        'insuranceConfirmedAt' => new DateTimeImmutable('2026-11-02'),
        'today' => new DateTimeImmutable('2026-11-29'),
    ], $overrides);

    return new QrIssueGateInput(...$values);
}

it('launched が false なら、5 つが全部空でも通す', function (): void {
    $result = (new QrIssueGate)->check(gateInput([
        'launched' => false,
        'agreementVersion' => null,
        'agreementSignedAt' => null,
        'permitNo' => null,
        'permitExpiresOn' => null,
        'insuranceConfirmedAt' => null,
    ]));

    expect($result->allowed)->toBeTrue();
    expect($result->reasons)->toBe([]);
});

it('launched が false なら、許可が切れていても通す', function (): void {
    $result = (new QrIssueGate)->check(gateInput([
        'launched' => false,
        'permitExpiresOn' => new DateTimeImmutable('2026-11-28'),
    ]));

    expect($result->allowed)->toBeTrue();
    expect($result->reasons)->toBe([]);
});

it('launched が true で 5 つがそろい、期限内なら通す', function (): void {
    $result = (new QrIssueGate)->check(gateInput());

    expect($result->allowed)->toBeTrue();
    expect($result->reasons)->toBe([]);
});

it(':dataset なら拒み、その理由だけを返す', function (array $overrides, GateReason $reason): void {
    $result = (new QrIssueGate)->check(gateInput($overrides));

    expect($result->allowed)->toBeFalse();
    expect($result->reasons)->toBe([$reason]);
})->with([
    '取り決めの版が無い' => [['agreementVersion' => null], GateReason::AgreementVersion],
    '取り決めの版が空文字' => [['agreementVersion' => ''], GateReason::AgreementVersion],
    '取り決めの版が半角の空白だけ' => [['agreementVersion' => "  \t\n"], GateReason::AgreementVersion],
    '取り決めの版が全角の空白だけ' => [['agreementVersion' => "\u{3000}\u{3000}"], GateReason::AgreementVersion],
    '取り決めを結んだ日が無い' => [['agreementSignedAt' => null], GateReason::AgreementSignedAt],
    '許可の番号が無い' => [['permitNo' => null], GateReason::PermitNo],
    '許可の番号が空文字' => [['permitNo' => ''], GateReason::PermitNo],
    '許可の番号が空白だけ' => [['permitNo' => " \u{3000} "], GateReason::PermitNo],
    '許可の期限が無い' => [['permitExpiresOn' => null], GateReason::PermitExpiresOn],
    '許可の期限が昨日' => [['permitExpiresOn' => new DateTimeImmutable('2026-11-28')], GateReason::PermitExpired],
    '保険を確かめた日が無い' => [['insuranceConfirmedAt' => null], GateReason::InsuranceConfirmedAt],
]);

it('許可の期限が :dataset なら通す', function (DateTimeImmutable $expiresOn): void {
    $result = (new QrIssueGate)->check(gateInput(['permitExpiresOn' => $expiresOn]));

    expect($result->allowed)->toBeTrue();
    expect($result->reasons)->toBe([]);
})->with([
    '今日' => [new DateTimeImmutable('2026-11-29')],
    '今日（時刻つき）' => [new DateTimeImmutable('2026-11-29 23:59:59')],
    '明日' => [new DateTimeImmutable('2026-11-30')],
]);

it('期限と今日は日の単位で比べ、時刻を見ない', function (): void {
    $result = (new QrIssueGate)->check(gateInput([
        'permitExpiresOn' => new DateTimeImmutable('2026-11-29 00:00:00'),
        'today' => new DateTimeImmutable('2026-11-29 23:59:59'),
    ]));

    expect($result->allowed)->toBeTrue();
});

it('字の前後に空白があっても、中身があれば空と見ない', function (): void {
    $result = (new QrIssueGate)->check(gateInput([
        'agreementVersion' => ' v1 ',
        'permitNo' => "\u{3000}第1号\u{3000}",
    ]));

    expect($result->allowed)->toBeTrue();
});

it('全部が足りないなら、理由を全部決まった順に返す', function (): void {
    $result = (new QrIssueGate)->check(gateInput([
        'agreementVersion' => null,
        'agreementSignedAt' => null,
        'permitNo' => ' ',
        'permitExpiresOn' => null,
        'insuranceConfirmedAt' => null,
    ]));

    expect($result->allowed)->toBeFalse();
    expect($result->reasons)->toBe([
        GateReason::AgreementVersion,
        GateReason::AgreementSignedAt,
        GateReason::PermitNo,
        GateReason::PermitExpiresOn,
        GateReason::InsuranceConfirmedAt,
    ]);
});

it('期限が切れていて、ほかも足りないなら、切れた理由も一緒に返す', function (): void {
    $result = (new QrIssueGate)->check(gateInput([
        'agreementVersion' => null,
        'agreementSignedAt' => null,
        'permitNo' => null,
        'permitExpiresOn' => new DateTimeImmutable('2026-11-28'),
        'insuranceConfirmedAt' => null,
    ]));

    expect($result->allowed)->toBeFalse();
    expect($result->reasons)->toBe([
        GateReason::AgreementVersion,
        GateReason::AgreementSignedAt,
        GateReason::PermitNo,
        GateReason::PermitExpired,
        GateReason::InsuranceConfirmedAt,
    ]);
});
