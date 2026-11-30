<?php

declare(strict_types=1);

namespace App\Support\Stripe\Exceptions;

/**
 * Stripe から返事が来なかった（打ち切り・つながらない。再試行の 1 回の後）。
 * 向こうで作られたかは分からない。同じ冪等キーでやり直せば二重にならない。
 */
final class StripeTimedOut extends StripeRequestFailed {}
