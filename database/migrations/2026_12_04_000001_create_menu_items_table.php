<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 店の品目（設計書 §10-3・§6-2 K-5・K-6・Q-43・D-28）。店の持ち物で、kitchen_id を持つ（§11-2 の 1）。
| 単価は円の整数で税込。税の区分は REDUCED（飲食料品・既定）か STANDARD（飲食料品でないもの）。
| is_daily は日替わりの枠（品名はお弁当の日ごとに daily_menus に持つ）。is_resting は品目の「休み」（QR に出さない）。
| 消すのは soft delete（deleted_at）。
| 一意 (id, kitchen_id) は、menu_item_images と daily_menus の複合 FK の相手になる（店をまたがせない・§11-2 の 6）。
| tax_category は utf8mb4_0900_bin にする。大文字と小文字・後ろの空白を CHECK が見分ける。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    /**
     * MySQL の ENUM は使わない。範囲は CHECK で守る。
     *
     * @var array<string, string>
     */
    private const array CHECKS = [
        // 単価は 0〜100,000 円
        'menu_items_unit_price_check' => 'unit_price BETWEEN 0 AND 100000',
        'menu_items_tax_category_check' => "tax_category IN ('REDUCED','STANDARD')",
    ];

    public function up(): void
    {
        if (! Schema::hasTable('menu_items')) {
            Schema::create('menu_items', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('kitchen_id');
                $table->string('name', 100);
                $table->unsignedInteger('unit_price');
                $table->string('tax_category', 20)->collation('utf8mb4_0900_bin')->default('REDUCED');
                $table->boolean('is_daily')->default(false);
                $table->boolean('is_resting')->default(false);
                $table->integer('sort_order')->default(0);
                $table->dateTime('deleted_at', 6)->nullable();
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);
            });
        }

        // 複合 FK の相手。MySQL 8.4 は相手の列に一意の索引が要る
        if (! Schema::hasIndex('menu_items', 'menu_items_id_kitchen_id_unique')) {
            Schema::table('menu_items', function (Blueprint $table): void {
                $table->unique(['id', 'kitchen_id']);
            });
        }

        // 外部キーより先に置く。kitchen_id の外部キーはこの索引を使う（別の索引を作らせない）
        if (! Schema::hasIndex('menu_items', 'menu_items_kitchen_id_deleted_at_sort_order_index')) {
            Schema::table('menu_items', function (Blueprint $table): void {
                $table->index(['kitchen_id', 'deleted_at', 'sort_order']);
            });
        }

        if (! Schema::hasForeignKey('menu_items', 'menu_items_kitchen_id_foreign')) {
            Schema::table('menu_items', function (Blueprint $table): void {
                $table->foreign('kitchen_id')->references('id')->on('kitchens')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        foreach (self::CHECKS as $name => $expression) {
            $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', 'menu_items')
                ->where('CONSTRAINT_NAME', $name)
                ->where('CONSTRAINT_TYPE', 'CHECK')
                ->exists();

            if (! $hasCheck) {
                DB::statement('ALTER TABLE menu_items ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
            }
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('menu_items');
    }
};
