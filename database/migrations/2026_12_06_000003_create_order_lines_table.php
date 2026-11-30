<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 注文の明細（設計書 §10-3・§6-5・D-28）。追記だけで、行を書き換えない。だから updated_at を持たない。
| 品名・店の価格（unit_price）・売値（sale_price）・税の区分・率を、注文を作ったときの値で写して固める
| （取り分と税率ごとの合計を、後から同じ値で出せる）。
| 注文を消すと明細も消える（ON DELETE CASCADE）。注文の行は消さない（§10-5）。
| 品目は soft delete なので、明細の指す品目の行は残る（menu_items を物理で消すと外部キーが断る）。
| お金と数は整数。負の値は CHECK で断る（unsigned にすると型の範囲で先に断られ、CHECK が効いているかを試せない）。
| tax_category は utf8mb4_0900_bin にする。大文字と小文字・後ろの空白を CHECK が見分ける（menu_items と同じ）。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    /**
     * MySQL の ENUM は使わない。VARCHAR と CHECK にする（値を足すときは CHECK を作り直す）。
     *
     * @var array<string, string>
     */
    private const array CHECKS = [
        'order_lines_quantity_check' => 'quantity >= 1',
        'order_lines_unit_price_check' => 'unit_price >= 0',
        // 売値は店の価格＋現場の加算額（SalePrice）
        'order_lines_sale_price_check' => 'sale_price >= unit_price',
        'order_lines_tax_rate_check' => 'tax_rate IN (1,8,10)',
        'order_lines_tax_category_check' => "tax_category IN ('REDUCED','STANDARD')",
    ];

    public function up(): void
    {
        if (! Schema::hasTable('order_lines')) {
            Schema::create('order_lines', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('menu_item_id');
                // 品名の控え（日替わりはその日の品名）。長さは menu_items・daily_menus と同じ
                $table->string('name', 100);
                // 店の価格（税込・円）
                $table->integer('unit_price');
                // 売値（店の価格＋加算額・税込・円）
                $table->integer('sale_price');
                $table->string('tax_category', 20)->collation('utf8mb4_0900_bin');
                // 率（%）
                $table->unsignedTinyInteger('tax_rate');
                $table->integer('quantity');
                $table->dateTime('created_at', 6);
            });
        }

        // 外部キーより先に置く。外部キーはこの索引を使う（別の索引を作らせない）
        foreach (['order_id', 'menu_item_id'] as $column) {
            if (! Schema::hasIndex('order_lines', 'order_lines_'.$column.'_index')) {
                Schema::table('order_lines', function (Blueprint $table) use ($column): void {
                    $table->index($column);
                });
            }
        }

        if (! Schema::hasForeignKey('order_lines', 'order_lines_order_id_foreign')) {
            Schema::table('order_lines', function (Blueprint $table): void {
                $table->foreign('order_id')->references('id')->on('orders')
                    ->cascadeOnDelete()->restrictOnUpdate();
            });
        }

        if (! Schema::hasForeignKey('order_lines', 'order_lines_menu_item_id_foreign')) {
            Schema::table('order_lines', function (Blueprint $table): void {
                $table->foreign('menu_item_id')->references('id')->on('menu_items')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        foreach (self::CHECKS as $name => $expression) {
            $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', 'order_lines')
                ->where('CONSTRAINT_NAME', $name)
                ->where('CONSTRAINT_TYPE', 'CHECK')
                ->exists();

            if (! $hasCheck) {
                DB::statement('ALTER TABLE order_lines ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
            }
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('order_lines');
    }
};
