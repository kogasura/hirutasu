<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 表のテストの共通の手。Pest のテストのファイルに全体の名前の関数や定数を置くと、2 つ目のファイルで再定義になるので、ここに集める。
 */
final class SchemaAssertions
{
    /**
     * kitchens に後から列と CHECK を足す migration のファイル。
     */
    public const string KITCHEN_PROFILE_COLUMNS_MIGRATION = '2026_12_02_000001_add_profile_columns_to_kitchens_table.php';

    /**
     * 前の版のコードが kitchens に書く列だけの行。
     */
    public const array KITCHEN_PREVIOUS_ROW = [
        'notify_email' => 'owner@example.jp',
        'created_at' => '2026-12-01 00:00:00.000000',
        'updated_at' => '2026-12-01 00:00:00.000000',
    ];

    /**
     * migration のファイルを読み、その物を返す。
     */
    public static function loadMigration(string $file): Migration
    {
        $migration = require database_path('migrations/'.$file);
        assert($migration instanceof Migration);

        return $migration;
    }

    /**
     * 表の CHECK の名前の一覧（名前の順）。
     *
     * @return list<string>
     */
    public static function checkConstraints(string $table): array
    {
        /** @var list<string> */
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->orderBy('CONSTRAINT_NAME')
            ->pluck('CONSTRAINT_NAME')
            ->all();
    }

    /**
     * 列の型の一覧（列名 => COLUMN_TYPE と NULL の可否）。
     *
     * @return array<string, string>
     */
    public static function columnTypes(string $table): array
    {
        $columns = [];

        foreach (Schema::getColumns($table) as $column) {
            $columns[$column['name']] = $column['type'].($column['nullable'] ? ' null' : ' not null');
        }

        return $columns;
    }

    /**
     * 表の索引の一覧（名前 => [列, 一意か]）。
     *
     * @return array<string, array{list<string>, bool}>
     */
    public static function indexes(string $table): array
    {
        $indexes = [];

        foreach (Schema::getIndexes($table) as $index) {
            $indexes[$index['name']] = [$index['columns'], $index['unique']];
        }

        return $indexes;
    }

    /**
     * 表の形の写し（列・索引・外部キー・CHECK）。やり直しの前と後を比べる。
     *
     * @return array<string, mixed>
     */
    public static function snapshot(string $table): array
    {
        return [
            'columns' => self::columnTypes($table),
            'indexes' => Schema::getIndexes($table),
            'foreign_keys' => Schema::getForeignKeys($table),
            'checks' => self::checkConstraints($table),
        ];
    }
}
