<?php

declare(strict_types=1);

namespace App\Support\Stripe\Exceptions;

/**
 * 同じ冪等キーの要求がまだ向こうで処理中（HTTP 409・再試行の 1 回の後）。
 * 失敗と決めず、「依頼し損ね」として後で拾い直す（設計書 §12-1）。
 */
final class StripeIdempotencyConflict extends StripeRequestFailed {}
