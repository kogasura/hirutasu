<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 店の日ごとの例外（設計書 D-63・§10-3・§6-2 K-9・Q-04）。表の名前は kitchen_closures のまま、行を「毎週の決まりと違う日」にする。
| is_open が false の行は臨時休業（毎週は営業の日を休む）、true の行は臨時営業（毎週は休みの日を営業する）。
| 列を足すだけ（Expand）。前からある行は休業日なので、既定の false のまま「休み」になる。
| 前の版のコードは is_open を書かず、行があれば休みとして読むので、既定の false のままで食い違わない。
| MySQL の DDL はトランザクションに入らないので、やり直しても落ちない形にする（列があれば足さない）。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('kitchen_closures', 'is_open')) {
            Schema::table('kitchen_closures', function (Blueprint $table): void {
                $table->boolean('is_open')->default(false)->after('date');
            });
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        if (Schema::hasColumn('kitchen_closures', 'is_open')) {
            Schema::table('kitchen_closures', function (Blueprint $table): void {
                $table->dropColumn('is_open');
            });
        }
    }
};
