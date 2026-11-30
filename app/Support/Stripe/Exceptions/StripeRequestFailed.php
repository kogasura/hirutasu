<?php

declare(strict_types=1);

namespace App\Support\Stripe\Exceptions;

use RuntimeException;

/**
 * Stripe への要求が通らなかった（下の 4 つの例外のどれでもない失敗も、この型で投げる）。
 * 呼ぶ側は SDK の例外でなく、この型と子の型だけを受ける。
 * メッセージに鍵・PII（customer_details など）を載せない。
 *
 * SDK の例外は previous に付けない。SDK の文には Stripe の返事の文（伏せた鍵の末尾など）が入り、
 * ログは previous の文も書くため。調べる手がかりは、HTTP の状態・Stripe のコード・request_id だけを持つ。
 */
class StripeRequestFailed extends RuntimeException
{
    final public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?string $stripeCode = null,
        public readonly ?string $requestId = null,
    ) {
        parent::__construct($message);
    }

    /**
     * ログの context（Laravel は report のときに読む）。値の無い項目は出さない。
     *
     * @return array<string, int|string>
     */
    public function context(): array
    {
        return array_filter([
            'stripe_http_status' => $this->httpStatus,
            'stripe_code' => $this->stripeCode,
            'stripe_request_id' => $this->requestId,
        ], static fn (int|string|null $value): bool => $value !== null);
    }
}
