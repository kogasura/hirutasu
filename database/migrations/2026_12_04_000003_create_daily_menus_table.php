<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 日替わりの品名（設計書 §10-3・§6-2 K-6・D-41）。日替わりの枠（menu_items.is_daily）× お弁当の日 → 品名。
| 品名の無い日の枠は QR に出さない（枠の名前を品名に流用しない）。
| service_date は JST の日付（DATE）。索引 (kitchen_id, service_date) で店の月表を引く。
| 複合 FK (menu_item_id, kitchen_id) → menu_items(id, kitchen_id) で、別の店の枠に品名を入れさせない（§11-2 の 6）。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('daily_menus')) {
            Schema::create('daily_menus', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('menu_item_id');
                $table->unsignedBigInteger('kitchen_id');
                $table->date('service_date');
                $table->string('name', 100);
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);
            });
        }

        // 枠 × 日に品名は 1 つ
        if (! Schema::hasIndex('daily_menus', 'daily_menus_menu_item_id_service_date_unique')) {
            Schema::table('daily_menus', function (Blueprint $table): void {
                $table->unique(['menu_item_id', 'service_date']);
            });
        }

        // 店の月表を引く（店 × 日の範囲）
        if (! Schema::hasIndex('daily_menus', 'daily_menus_kitchen_id_service_date_index')) {
            Schema::table('daily_menus', function (Blueprint $table): void {
                $table->index(['kitchen_id', 'service_date']);
            });
        }

        if (! Schema::hasForeignKey('daily_menus', 'daily_menus_menu_item_id_kitchen_id_foreign')) {
            Schema::table('daily_menus', function (Blueprint $table): void {
                $table->foreign(['menu_item_id', 'kitchen_id'])->references(['id', 'kitchen_id'])->on('menu_items')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('daily_menus');
    }
};
