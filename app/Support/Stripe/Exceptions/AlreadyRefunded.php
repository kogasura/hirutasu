<?php

declare(strict_types=1);

namespace App\Support\Stripe\Exceptions;

/**
 * 返金を頼んだら、もう返金済みだった（Stripe の charge_already_refunded）。
 * 失敗にせず、注文の返金の状態を引き直す（M3 の計画 PR-9）。
 */
final class AlreadyRefunded extends StripeRequestFailed {}
