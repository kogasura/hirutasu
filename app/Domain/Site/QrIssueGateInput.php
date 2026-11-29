<?php

declare(strict_types=1);

namespace App\Domain\Site;

use DateTimeInterface;

/**
 * QR の関門に渡す値（設計書 §6-1 O-2・O-21・§10-3 の kitchens の 5 列）。
 * 日付と今日は DateTimeInterface（Carbon も CarbonImmutable も可）で渡す。
 * 関門は比べる前に JstDate::dateOf で JST の日付に直す。UTC の now() や DATE の列のキャストをそのまま渡してよい。
 */
final readonly class QrIssueGateInput
{
    public function __construct(
        public bool $launched,
        public ?string $agreementVersion,
        public ?DateTimeInterface $agreementSignedAt,
        public ?string $permitNo,
        public ?DateTimeInterface $permitExpiresOn,
        public ?DateTimeInterface $insuranceConfirmedAt,
        public DateTimeInterface $today,
    ) {}
}
