<?php

declare(strict_types=1);

namespace App\Support\Stripe\Exceptions;

use RuntimeException;

/**
 * Stripe への要求が通らなかった（下の 4 つの例外のどれでもない失敗も、この型で投げる）。
 * 呼ぶ側は SDK の例外でなく、この型と子の型だけを受ける。
 * メッセージに鍵・PII（customer_details など）を載せない。
 */
class StripeRequestFailed extends RuntimeException {}
