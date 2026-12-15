<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| お弁当の日の進み具合（設計書 K-11・§10-3）。店が「承知しました」「作り終えました」を押した時刻（UTC）。まだなら NULL。
| 届けたは現場ごとなので kitchen_deliveries に持つ。
| 列を足すだけ（Expand）。前の版のコードは読み書きしないので、NULL のままで食い違わない。
| MySQL の DDL はトランザクションに入らないので、やり直しても落ちない形にする（列があれば足さない）。
*/
return new class extends Migration
{
    private const array COLUMNS = ['accepted_at', 'cooked_at'];

    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (! Schema::hasColumn('service_days', $column)) {
                Schema::table('service_days', function (Blueprint $table) use ($column): void {
                    $table->dateTime($column, 6)->nullable();
                });
            }
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('service_days', $column)) {
                Schema::table('service_days', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
