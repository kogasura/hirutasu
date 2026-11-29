<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SchemaAssertions;

uses(RefreshDatabase::class);

// 足した列（列名 => 型と NULL の可否）
const KITCHEN_ADDED_COLUMNS = [
    'prefecture' => 'tinyint unsigned null',
    'address' => 'varchar(255) null',
    'phone' => 'varchar(20) null',
    'hours' => 'varchar(100) null',
    'closed_days_text' => 'varchar(100) null',
    'intro' => 'text null',
    'notify_emails_cc' => 'json null',
    'business_weekdays' => 'tinyint unsigned not null',
    'image_quota' => 'smallint unsigned not null',
    'permit_no' => 'varchar(50) null',
    'permit_expires_on' => 'date null',
    'agreement_version' => 'varchar(20) null',
    'agreement_signed_at' => 'date null',
    'insurance_confirmed_at' => 'date null',
];

beforeEach(function (): void {
    $this->kitchen = SchemaAssertions::KITCHEN_PREVIOUS_ROW;
});

it('kitchens の列は元の 10 列と足した 14 列だけ', function (): void {
    $columns = array_keys(SchemaAssertions::columnTypes('kitchens'));
    $expected = [
        'id', 'name', 'status', 'approved_via', 'published_at', 'suspended_at', 'notify_email', 'deleted_at', 'created_at', 'updated_at',
        ...array_keys(KITCHEN_ADDED_COLUMNS),
    ];
    sort($columns);
    sort($expected);

    expect($columns)->toBe($expected);
});

it('足した列は決めた型と NULL の可否', function (): void {
    expect(array_intersect_key(SchemaAssertions::columnTypes('kitchens'), KITCHEN_ADDED_COLUMNS))->toBe(KITCHEN_ADDED_COLUMNS);
});

it('前の版のコードの列だけで作れて、営業する曜日は月〜金・写真の枠は 50・ほかは NULL', function (): void {
    $id = DB::table('kitchens')->insertGetId($this->kitchen);
    $row = (array) DB::table('kitchens')->where('id', $id)->first(array_keys(KITCHEN_ADDED_COLUMNS));

    expect($row)->toBe([
        'prefecture' => null,
        'address' => null,
        'phone' => null,
        'hours' => null,
        'closed_days_text' => null,
        'intro' => null,
        'notify_emails_cc' => null,
        'business_weekdays' => 31,
        'image_quota' => 50,
        'permit_no' => null,
        'permit_expires_on' => null,
        'agreement_version' => null,
        'agreement_signed_at' => null,
        'insurance_confirmed_at' => null,
    ]);
});

it('CHECK は範囲の中の値を通す', function (array $row): void {
    $id = DB::table('kitchens')->insertGetId([...$this->kitchen, ...$row]);

    $saved = (array) DB::table('kitchens')->where('id', $id)->first(array_keys($row));
    expect($saved)->toBe($row);
})->with([
    '北海道（1）' => [['prefecture' => 1]],
    '沖縄（47）' => [['prefecture' => 47]],
    'どの曜日も休み（0）' => [['business_weekdays' => 0]],
    '毎日（127）' => [['business_weekdays' => 127]],
]);

it('CHECK は範囲の外の値を断る', function (array $row, string $check): void {
    expect(fn () => DB::table('kitchens')->insert([...$this->kitchen, ...$row]))
        ->toThrow(QueryException::class, $check);
})->with([
    'prefecture が 0' => [['prefecture' => 0], 'kitchens_prefecture_check'],
    'prefecture が 48' => [['prefecture' => 48], 'kitchens_prefecture_check'],
    'business_weekdays が 128' => [['business_weekdays' => 128], 'kitchens_business_weekdays_check'],
]);

it('CHECK は書き換えでも効く', function (): void {
    $id = DB::table('kitchens')->insertGetId($this->kitchen);

    expect(fn () => DB::table('kitchens')->where('id', $id)->update(['prefecture' => 48]))
        ->toThrow(QueryException::class, 'kitchens_prefecture_check');
    expect(fn () => DB::table('kitchens')->where('id', $id)->update(['business_weekdays' => 128]))
        ->toThrow(QueryException::class, 'kitchens_business_weekdays_check');
});

/*
| ここから下は DDL を流す。DDL がトランザクションを確定させると、RefreshDatabase は次のテストの前に migrate:fresh を流し直す。
| finally の up は、同じテストの中で後の検査を続けるための物。
*/

it('up を 2 回流しても落ちず、形は変わらない', function (): void {
    $migration = SchemaAssertions::loadMigration(SchemaAssertions::KITCHEN_PROFILE_COLUMNS_MIGRATION);
    $before = SchemaAssertions::snapshot('kitchens');

    try {
        $migration->up();
        $migration->up();

        expect(SchemaAssertions::snapshot('kitchens'))->toBe($before);
    } finally {
        $migration->up();
    }
});

it('途中で落ちて列と CHECK が欠けた表に、やり直しで残りを足す', function (): void {
    $migration = SchemaAssertions::loadMigration(SchemaAssertions::KITCHEN_PROFILE_COLUMNS_MIGRATION);
    $before = SchemaAssertions::snapshot('kitchens');

    try {
        DB::statement('ALTER TABLE kitchens DROP CONSTRAINT kitchens_business_weekdays_check');
        Schema::table('kitchens', function ($table): void {
            $table->dropColumn(['business_weekdays', 'intro', 'insurance_confirmed_at']);
        });

        $migration->up();

        $after = SchemaAssertions::snapshot('kitchens');
        // 足し直した列は表の後ろに付くので、列の並びは見ない
        ksort($before['columns']);
        ksort($after['columns']);
        expect($after)->toBe($before);
    } finally {
        $migration->up();
    }
});

it('前からある行には、営業する曜日と写真の枠の既定が入り、ほかは NULL', function (): void {
    $migration = SchemaAssertions::loadMigration(SchemaAssertions::KITCHEN_PROFILE_COLUMNS_MIGRATION);
    $id = null;

    try {
        $migration->down();
        expect(array_intersect_key(SchemaAssertions::columnTypes('kitchens'), KITCHEN_ADDED_COLUMNS))->toBe([])
            ->and(array_intersect(SchemaAssertions::checkConstraints('kitchens'), ['kitchens_prefecture_check', 'kitchens_business_weekdays_check']))->toBe([]);

        $id = DB::table('kitchens')->insertGetId($this->kitchen);

        $migration->up();

        $row = (array) DB::table('kitchens')->where('id', $id)->first(array_keys(KITCHEN_ADDED_COLUMNS));
        expect(array_filter($row, fn (mixed $value): bool => $value !== null))->toBe(['business_weekdays' => 31, 'image_quota' => 50]);
    } finally {
        $migration->up();
        if ($id !== null) {
            DB::table('kitchens')->where('id', $id)->delete();
        }
    }
});
