<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 品目の写真（設計書 §10-3・§6-2 K-7・§9-9）。中身はファイルに置き、この表は印だけを持つ。1 品目 1 枚。
| public_key は認証なしの URL に使う鍵（24 バイトの乱数の base64url・32 文字）。大文字と小文字を分けて比べるため ascii_bin にする。
| 新しく保存するのは JPEG だけ。CHECK は前からの PNG・WebP も通す。
| content_type は utf8mb4_0900_bin にする。大文字と小文字・後ろの空白を CHECK が見分ける。
| 複合 FK (menu_item_id, kitchen_id) → menu_items(id, kitchen_id) で、別の店の品目に写真を付けさせない（§11-2 の 6）。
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
        'menu_item_images_content_type_check' => "content_type IN ('image/jpeg','image/png','image/webp')",
        // 1MB まで
        'menu_item_images_byte_size_check' => 'byte_size > 0 AND byte_size <= 1048576',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('menu_item_images')) {
            Schema::create('menu_item_images', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('menu_item_id');
                $table->unsignedBigInteger('kitchen_id');
                $table->char('public_key', 32)->charset('ascii')->collation('ascii_bin');
                $table->string('content_type', 20)->collation('utf8mb4_0900_bin');
                $table->unsignedInteger('byte_size');
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);
            });
        }

        // 1 品目 1 枚
        if (! Schema::hasIndex('menu_item_images', 'menu_item_images_menu_item_id_unique')) {
            Schema::table('menu_item_images', function (Blueprint $table): void {
                $table->unique('menu_item_id');
            });
        }

        if (! Schema::hasIndex('menu_item_images', 'menu_item_images_public_key_unique')) {
            Schema::table('menu_item_images', function (Blueprint $table): void {
                $table->unique('public_key');
            });
        }

        if (! Schema::hasForeignKey('menu_item_images', 'menu_item_images_menu_item_id_kitchen_id_foreign')) {
            Schema::table('menu_item_images', function (Blueprint $table): void {
                $table->foreign(['menu_item_id', 'kitchen_id'])->references(['id', 'kitchen_id'])->on('menu_items')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        foreach (self::CHECKS as $name => $expression) {
            $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', 'menu_item_images')
                ->where('CONSTRAINT_NAME', $name)
                ->where('CONSTRAINT_TYPE', 'CHECK')
                ->exists();

            if (! $hasCheck) {
                DB::statement('ALTER TABLE menu_item_images ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
            }
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('menu_item_images');
    }
};
