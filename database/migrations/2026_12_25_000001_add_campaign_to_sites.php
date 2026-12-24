<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 現場のキャンペーンの表示（D-114）。列を足すだけ（Expand）。既定があるので、前の版のコードでも動く。
| campaign_on が true の現場は、注文者のメニューの上に「ただいまキャンペーン価格です」の帯を出す。
| campaign_ends_on は終わりの日（JST の日付・空でよい）。過ぎた日からは帯を出さない。加算額とは連動しない。
| 前からある行は false・NULL（帯を出さない）。
| MySQL の DDL はトランザクションに入らないので、やり直しても落ちない形にする（列があれば足さない）。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sites', 'campaign_on')) {
            Schema::table('sites', function (Blueprint $table): void {
                $table->boolean('campaign_on')->default(false)->after('markup');
            });
        }

        if (! Schema::hasColumn('sites', 'campaign_ends_on')) {
            Schema::table('sites', function (Blueprint $table): void {
                $table->date('campaign_ends_on')->nullable()->after('campaign_on');
            });
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        foreach (['campaign_ends_on', 'campaign_on'] as $column) {
            if (Schema::hasColumn('sites', $column)) {
                Schema::table('sites', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
