<?php

declare(strict_types=1);

namespace App\Support\Stripe\Exceptions;

/**
 * 決済画面を閉じる（expire）のを Stripe が断った（もう open でない・払い終えた・払っている途中など）。
 * 呼ぶ側は握って、決済画面を引き直してから状態を決める（設計書 §12-1・片付け）。
 */
final class CheckoutExpireRejected extends StripeRequestFailed {}
