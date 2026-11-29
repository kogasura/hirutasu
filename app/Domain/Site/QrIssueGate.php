<?php

declare(strict_types=1);

namespace App\Domain\Site;

use DateTimeImmutable;

/**
 * QR を出す前の関門（設計書 §6-1 O-2・O-21・§2 D-27・D-39）。
 *
 * 販売を始めた後（launched=true）だけ効く。トライアル（false）の間は 5 つが空でも通す。
 * true のときは、5 つがそろい、営業許可が期限内でなければ拒む。期限の日の当日は有効。
 */
final class QrIssueGate
{
    public function check(QrIssueGateInput $in): QrIssueGateResult
    {
        if (! $in->launched) {
            return new QrIssueGateResult([]);
        }

        $reasons = [];

        if (self::isBlank($in->agreementVersion)) {
            $reasons[] = GateReason::AgreementVersion;
        }

        if ($in->agreementSignedAt === null) {
            $reasons[] = GateReason::AgreementSignedAt;
        }

        if (self::isBlank($in->permitNo)) {
            $reasons[] = GateReason::PermitNo;
        }

        if ($in->permitExpiresOn === null) {
            $reasons[] = GateReason::PermitExpiresOn;
        } elseif (self::day($in->permitExpiresOn) < self::day($in->today)) {
            $reasons[] = GateReason::PermitExpired;
        }

        if ($in->insuranceConfirmedAt === null) {
            $reasons[] = GateReason::InsuranceConfirmedAt;
        }

        return new QrIssueGateResult($reasons);
    }

    /** 無い字と、空白（全角を含む）だけの字は空と見る。 */
    private static function isBlank(?string $value): bool
    {
        return $value === null || preg_replace('/[\s\x{3000}]+/u', '', $value) === '';
    }

    /** 日の単位の比べ口。Y-m-d の字は辞書の順で比べてよい。 */
    private static function day(DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d');
    }
}
