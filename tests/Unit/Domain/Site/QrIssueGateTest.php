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
function qrIssueGateInput(array $overrides = []): QrIssueGateInput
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

it('launched が false なら :dataset でも通す', function (array $overrides): void {
    $result = (new QrIssueGate)->check(qrIssueGateInput(['launched' => false, ...$overrides]));

    expect($result->allowed)->toBeTrue();
    expect($result->reasons)->toBe([]);
})->with([
    '5 つが全部空' => [[
        'agreementVersion' => null,
        'agreementSignedAt' => null,
        'permitNo' => null,
        'permitExpiresOn' => null,
        'insuranceConfirmedAt' => null,
    ]],
    '許可の期限が昨日' => [['permitExpiresOn' => new DateTimeImmutable('2026-11-28')]],
]);

it('launched が true で 5 つがそろい、期限内なら通す', function (): void {
    $result = (new QrIssueGate)->check(qrIssueGateInput());

    expect($result->allowed)->toBeTrue();
    expect($result->reasons)->toBe([]);
});

it(':dataset なら拒み、その理由だけを返す', function (array $overrides, GateReason $reason): void {
    $result = (new QrIssueGate)->check(qrIssueGateInput($overrides));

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

it('許可の期限と今日が :dataset なら通す', function (DateTimeImmutable $expiresOn, DateTimeImmutable $today): void {
    $result = (new QrIssueGate)->check(qrIssueGateInput(['permitExpiresOn' => $expiresOn, 'today' => $today]));

    expect($result->allowed)->toBeTrue();
    expect($result->reasons)->toBe([]);
})->with([
    '同じ日' => [new DateTimeImmutable('2026-11-29'), new DateTimeImmutable('2026-11-29')],
    '同じ日で、期限の時刻が今日より早い（時刻を見ない）' => [
        new DateTimeImmutable('2026-11-29 00:00:00'),
        new DateTimeImmutable('2026-11-29 23:59:59'),
    ],
    // 今日を JST に直すと 2026-11-30 になるが、関門は渡された日の字だけを見る。
    '同じ日の字で、タイムゾーンが違う（タイムゾーンを見ない）' => [
        new DateTimeImmutable('2026-11-29 00:00:00', new DateTimeZone('Asia/Tokyo')),
        new DateTimeImmutable('2026-11-29 22:00:00', new DateTimeZone('UTC')),
    ],
    '期限が明日' => [new DateTimeImmutable('2026-11-30'), new DateTimeImmutable('2026-11-29')],
]);

it('字の前後に空白があっても、中身があれば空と見ない', function (): void {
    $result = (new QrIssueGate)->check(qrIssueGateInput([
        'agreementVersion' => ' v1 ',
        'permitNo' => "\u{3000}第1号\u{3000}",
    ]));

    expect($result->allowed)->toBeTrue();
});

it('ほかの 4 つが足りず、許可の期限が :dataset なら、理由を全部決まった順に返す', function (?DateTimeImmutable $expiresOn, GateReason $permitReason): void {
    $result = (new QrIssueGate)->check(qrIssueGateInput([
        'agreementVersion' => null,
        'agreementSignedAt' => null,
        'permitNo' => ' ',
        'permitExpiresOn' => $expiresOn,
        'insuranceConfirmedAt' => null,
    ]));

    expect($result->allowed)->toBeFalse();
    expect($result->reasons)->toBe([
        GateReason::AgreementVersion,
        GateReason::AgreementSignedAt,
        GateReason::PermitNo,
        $permitReason,
        GateReason::InsuranceConfirmedAt,
    ]);
})->with([
    '無い' => [null, GateReason::PermitExpiresOn],
    '昨日' => [new DateTimeImmutable('2026-11-28'), GateReason::PermitExpired],
]);
