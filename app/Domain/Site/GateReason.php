<?php

declare(strict_types=1);

namespace App\Domain\Site;

/**
 * QR を出せない理由（設計書 §6-1 O-2・O-21）。
 * 並びは QrIssueGate が理由を返す順と同じ。
 */
enum GateReason
{
    /** 取り決めの版が無い。 */
    case AgreementVersion;

    /** 取り決めを結んだ日が無い。 */
    case AgreementSignedAt;

    /** 営業許可の番号が無い。 */
    case PermitNo;

    /** 営業許可の期限が無い。 */
    case PermitExpiresOn;

    /** 営業許可の期限が切れている。 */
    case PermitExpired;

    /** 保険を確かめた日が無い。 */
    case InsuranceConfirmedAt;
}
