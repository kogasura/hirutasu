<?php

declare(strict_types=1);

namespace App\Domain\Site;

/**
 * QR の関門の結果。理由が 1 つも無いときだけ通す。
 */
final readonly class QrIssueGateResult
{
    public bool $allowed;

    /**
     * @param  list<GateReason>  $reasons  足りない・切れた理由の全部
     */
    public function __construct(
        public array $reasons,
    ) {
        $this->allowed = $reasons === [];
    }
}
