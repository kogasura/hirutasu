<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * 表のテストの共通の値。Pest のテストのファイルに全体の名前の定数を置くと、2 つ目のファイルで再定義になるので、ここに集める。
 */
final class SchemaAssertions
{
    /**
     * kitchens に要る列だけの行（ほかの列は既定に任せる）。
     */
    public const array KITCHEN_PREVIOUS_ROW = [
        'notify_email' => 'owner@example.jp',
        'created_at' => '2026-12-01 00:00:00.000000',
        'updated_at' => '2026-12-01 00:00:00.000000',
    ];
}
