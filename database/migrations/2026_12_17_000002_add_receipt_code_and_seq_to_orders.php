<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 注文に、現場 × 店の記号の写しと、その組の通し番号を足す（設計書 §6-5・§10-3・D-80）。受取番号「A-0123」の元。
| 今ある注文は NULL のまま（お客さんに見せた No.0001 の形を変えない）。日ごとの連番 receipt_no と一意は残す。
| 列を足すだけ（Expand）。前の版のコードは 2 つとも書かないので NULL を許す。NULL は一意の索引で重なってよい。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    private const string UNIQUE = 'orders_site_id_kitchen_id_receipt_seq_unique';

    private const array CHECKS = [
        // 記号と通し番号は、両方あるか両方無いか
        'orders_receipt_code_seq_check' => '(receipt_code IS NULL) = (receipt_seq IS NULL)',
        // 通し番号を持つのは、受取番号を振った注文だけ
        'orders_receipt_seq_check' => 'receipt_seq IS NULL OR (receipt_seq >= 1 AND receipt_no IS NOT NULL)',
    ];

    public function up(): void
    {
        DB::statement('SET SESSION lock_wait_timeout = 5');

        if (! Schema::hasColumn('orders', 'receipt_code')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->string('receipt_code', 4)->charset('ascii')->collation('ascii_bin')->nullable()->after('receipt_no');
            });
        }

        if (! Schema::hasColumn('orders', 'receipt_seq')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->integer('receipt_seq')->nullable()->after('receipt_code');
            });
        }

        if (! Schema::hasIndex('orders', self::UNIQUE)) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->unique(['site_id', 'kitchen_id', 'receipt_seq'], self::UNIQUE);
            });
        }

        foreach (self::CHECKS as $name => $expression) {
            if (! $this->hasCheck($name)) {
                DB::statement('ALTER TABLE orders ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
            }
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        foreach (array_keys(self::CHECKS) as $name) {
            if ($this->hasCheck($name)) {
                DB::statement('ALTER TABLE orders DROP CHECK '.$name);
            }
        }

        if (Schema::hasIndex('orders', self::UNIQUE)) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dropUnique(self::UNIQUE);
            });
        }

        foreach (['receipt_seq', 'receipt_code'] as $column) {
            if (Schema::hasColumn('orders', $column)) {
                Schema::table('orders', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }

    private function hasCheck(string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'orders')
            ->where('CONSTRAINT_NAME', $name)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }
};
