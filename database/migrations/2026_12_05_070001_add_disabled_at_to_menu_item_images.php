<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 写真を 1 枚ずつ止める印（設計書 Q-25・§9-9・P-12）。列を足すだけ（Expand）。前の版のコードでも動く。
| disabled_at があれば、配信（/p/<publicKey>.jpg）は 404 にする。前からある行は NULL（止めていない）。
| MySQL の DDL はトランザクションに入らないので、やり直しても落ちない形にする（列があれば足さない）。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('menu_item_images', 'disabled_at')) {
            return;
        }

        Schema::table('menu_item_images', function (Blueprint $table): void {
            $table->dateTime('disabled_at', 6)->nullable()->after('byte_size');
        });
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        if (Schema::hasColumn('menu_item_images', 'disabled_at')) {
            Schema::table('menu_item_images', function (Blueprint $table): void {
                $table->dropColumn('disabled_at');
            });
        }
    }
};
