<?php

declare(strict_types=1);

namespace App\Support\Scheduling;

use RuntimeException;

/**
 * スケジューラのロックを数えられない（ロックの置き場が DB の cache でないなど）。
 * 文にキーの名前を入れない。
 */
final class ScheduleLocksUnavailable extends RuntimeException {}
