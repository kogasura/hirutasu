<?php

declare(strict_types=1);

namespace App\Domain\Site;

use App\Domain\Text\JpText;
use App\Domain\Time\JstDate;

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

        if (JpText::isBlank($in->agreementVersion ?? '')) {
            $reasons[] = GateReason::AgreementVersion;
        }

        if ($in->agreementSignedAt === null) {
            $reasons[] = GateReason::AgreementSignedAt;
        }

        if (JpText::isBlank($in->permitNo ?? '')) {
            $reasons[] = GateReason::PermitNo;
        }

        if ($in->permitExpiresOn === null) {
            $reasons[] = GateReason::PermitExpiresOn;
        } elseif (JstDate::dateOf($in->permitExpiresOn) < JstDate::dateOf($in->today)) {
            // Y-m-d の字は辞書の順で比べてよい。
            $reasons[] = GateReason::PermitExpired;
        }

        if ($in->insuranceConfirmedAt === null) {
            $reasons[] = GateReason::InsuranceConfirmedAt;
        }

        return new QrIssueGateResult($reasons);
    }
}
