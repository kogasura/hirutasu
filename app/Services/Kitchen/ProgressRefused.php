<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use DomainException;

/**
 * 進み具合（DayProgress）を、今は進められない・取り消せないときの例外。古い画面から押したときに出る。
 */
final class ProgressRefused extends DomainException {}
