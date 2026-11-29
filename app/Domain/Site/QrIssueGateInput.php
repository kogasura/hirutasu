<?php

declare(strict_types=1);

namespace App\Domain\Site;

use DateTimeImmutable;

/**
 * QR の関門に渡す値（設計書 §6-1 O-2・O-21・§10-3 の kitchens の 5 列）。
 * 日付は全部 JST の日付として渡す。関門は日の単位（Y-m-d）だけを見て、時刻とタイムゾーンは見ない。
 */
final readonly class QrIssueGateInput
{
    public function __construct(
        public bool $launched,
        public ?string $agreementVersion,
        public ?DateTimeImmutable $agreementSignedAt,
        public ?string $permitNo,
        public ?DateTimeImmutable $permitExpiresOn,
        public ?DateTimeImmutable $insuranceConfirmedAt,
        public DateTimeImmutable $today,
    ) {}
}
