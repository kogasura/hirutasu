<?php

declare(strict_types=1);

use App\Domain\Site\GateReason;
use App\Domain\Site\QrIssueGate;
use App\Domain\Site\QrIssueGateInput;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

// QR を出す前の関門を、値だけで確かめる。アプリも DB も起こさない。
// 日付はアプリと同じ形で渡す。DATE の列はキャストの形（UTC の 00:00）、今日は UTC の now() の形。

/** UTC の時刻を作る。 */
function qrIssueGateUtc(string $time): DateTimeImmutable
{
    return new DateTimeImmutable($time, new DateTimeZone('UTC'));
}

/**
 * 5 つがそろい、許可が期限内の入力に $overrides を上書きして作る。今日は 2026-11-29 の JST の 12:00（UTC の 03:00）。
 *
 * @param  array<string, mixed>  $overrides
 */
function qrIssueGateInput(array $overrides = []): QrIssueGateInput
{
    $values = array_merge([
        'launched' => true,
        'agreementVersion' => '2026-11',
        'agreementSignedAt' => qrIssueGateUtc('2026-11-01'),
        'permitNo' => '第12345号',
        'permitExpiresOn' => qrIssueGateUtc('2027-03-31'),
        'insuranceConfirmedAt' => qrIssueGateUtc('2026-11-02'),
        'today' => qrIssueGateUtc('2026-11-29 03:00:00'),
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
    '許可の期限が昨日' => [['permitExpiresOn' => qrIssueGateUtc('2026-11-28')]],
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
    '取り決めの版が UTF-8 として壊れた字' => [['agreementVersion' => "\xff"], GateReason::AgreementVersion],
    '取り決めの版が幅の無い空白（\p{Cf}）だけ' => [['agreementVersion' => "\u{200B}"], GateReason::AgreementVersion],
    '取り決めの版が NUL（\p{Cc}）だけ' => [['agreementVersion' => "\0"], GateReason::AgreementVersion],
    '取り決めを結んだ日が無い' => [['agreementSignedAt' => null], GateReason::AgreementSignedAt],
    '許可の番号が無い' => [['permitNo' => null], GateReason::PermitNo],
    '許可の番号が空文字' => [['permitNo' => ''], GateReason::PermitNo],
    '許可の番号が空白だけ' => [['permitNo' => " \u{3000} "], GateReason::PermitNo],
    '許可の番号が空白と見えない字だけ' => [['permitNo' => " \u{200B}\0\u{3000}"], GateReason::PermitNo],
    '許可の期限が無い' => [['permitExpiresOn' => null], GateReason::PermitExpiresOn],
    '許可の期限が昨日' => [['permitExpiresOn' => qrIssueGateUtc('2026-11-28')], GateReason::PermitExpired],
    '保険を確かめた日が無い' => [['insuranceConfirmedAt' => null], GateReason::InsuranceConfirmedAt],
]);

it('許可の期限と今日が :dataset なら通す', function (DateTimeInterface $expiresOn, DateTimeInterface $today): void {
    $result = (new QrIssueGate)->check(qrIssueGateInput(['permitExpiresOn' => $expiresOn, 'today' => $today]));

    expect($result->allowed)->toBeTrue();
    expect($result->reasons)->toBe([]);
})->with([
    '同じ日' => [qrIssueGateUtc('2026-11-29'), qrIssueGateUtc('2026-11-29 03:00:00')],
    '同じ日の JST の 23:59:59（UTC の 14:59:59）' => [qrIssueGateUtc('2026-11-29'), qrIssueGateUtc('2026-11-29 14:59:59')],
    '期限が明日' => [qrIssueGateUtc('2026-11-30'), qrIssueGateUtc('2026-11-29 03:00:00')],
    'Carbon で渡す' => [Carbon::parse('2026-11-29', 'UTC'), Carbon::parse('2026-11-29 03:00:00', 'UTC')],
    'CarbonImmutable で渡す' => [CarbonImmutable::parse('2026-11-29', 'UTC'), CarbonImmutable::parse('2026-11-29 03:00:00', 'UTC')],
]);

// UTC の now() をそのまま渡しても、JST の日付で比べる。
it('今日が :dataset なら、JST の前の日で切れた許可を拒む', function (DateTimeInterface $today): void {
    $result = (new QrIssueGate)->check(qrIssueGateInput(['permitExpiresOn' => qrIssueGateUtc('2026-11-29'), 'today' => $today]));

    expect($result->allowed)->toBeFalse();
    expect($result->reasons)->toBe([GateReason::PermitExpired]);
})->with([
    'UTC の 15:00（JST の次の日の 00:00）' => [qrIssueGateUtc('2026-11-29 15:00:00')],
    'UTC の 23:00（JST の次の日の 08:00）' => [qrIssueGateUtc('2026-11-29 23:00:00')],
    'CarbonImmutable の UTC の 23:00' => [CarbonImmutable::parse('2026-11-29 23:00:00', 'UTC')],
]);

it('字の前後に空白や見えない字があっても、中身があれば空と見ない', function (): void {
    $result = (new QrIssueGate)->check(qrIssueGateInput([
        'agreementVersion' => ' v1 ',
        'permitNo' => "\u{3000}第1号\u{200B}",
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
    '昨日' => [qrIssueGateUtc('2026-11-28'), GateReason::PermitExpired],
]);
