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
     * メニューの表の migration（ファイル => 表）。流す順に並べる。menu_item_images と daily_menus が menu_items を指すので、消すときは逆の順。
     */
    public const array MENU_MIGRATIONS = [
        '2026_12_04_000001_create_menu_items_table.php' => 'menu_items',
        '2026_12_04_000002_create_menu_item_images_table.php' => 'menu_item_images',
        '2026_12_04_000003_create_daily_menus_table.php' => 'daily_menus',
        '2026_12_04_000004_create_kitchen_closures_table.php' => 'kitchen_closures',
    ];

    /**
     * 注文の表の migration（ファイル => 表）。流す順に並べる。order_lines が orders を指すので、消すときは逆の順。
     */
    public const array ORDER_MIGRATIONS = [
        '2026_12_06_000002_create_orders_table.php' => 'orders',
        '2026_12_06_000003_create_order_lines_table.php' => 'order_lines',
    ];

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
     * 注文の表を外す（後の物から）。注文の表は service_days・site_qrs・sellers・menu_items を指すので、
     * 相手の表を消す試験と、外部キーが使う相手の索引を外す試験は、先にこれを呼ぶ。
     */
    public static function dropOrderTables(): void
    {
        foreach (array_reverse(array_keys(self::ORDER_MIGRATIONS)) as $file) {
            self::loadMigration($file)->down();
        }
    }

    /**
     * 注文の表を戻す（相手の表を戻した後に呼ぶ。up は何度流しても落ちない）。
     */
    public static function restoreOrderTables(): void
    {
        foreach (array_keys(self::ORDER_MIGRATIONS) as $file) {
            self::loadMigration($file)->up();
        }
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
     * 列の照合（無ければ null）。
     */
    public static function collation(string $table, string $column): ?string
    {
        return collect(Schema::getColumns($table))->firstWhere('name', $column)['collation'] ?? null;
    }

    /**
     * 外部キーを [名前, 列, 相手の表, 相手の列, 消すとき, 書き換えるとき] の形で、名前の順に返す。
     *
     * @return list<array{string, list<string>, string, list<string>, string, string}>
     */
    public static function foreignKeys(string $table): array
    {
        return collect(Schema::getForeignKeys($table))
            ->map(fn (array $key): array => [
                $key['name'], $key['columns'], $key['foreign_table'], $key['foreign_columns'], $key['on_delete'], $key['on_update'],
            ])
            ->sortBy(fn (array $key): string => $key[0])
            ->values()
            ->all();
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
