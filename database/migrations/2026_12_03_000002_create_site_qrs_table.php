<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 現場 × 店の QR（設計書 §10-3・§6-1 O-2）。運営の物（§10-1）。
| トークンは DB にハッシュだけを置く。NULL は止めた QR。大文字と小文字を分けて比べるため ascii_bin にする。
| 一意 (site_id, kitchen_id) は、後の orders の複合 FK (site_id, kitchen_id) の相手になる（MySQL 8.4 は相手に一意の索引が要る）。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('site_qrs')) {
            Schema::create('site_qrs', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id');
                $table->unsignedBigInteger('kitchen_id');
                $table->char('token_hash', 64)->charset('ascii')->collation('ascii_bin')->nullable();
                $table->dateTime('issued_at', 6)->nullable();
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);
            });
        }

        // 外部キーより先に置く。site_id の外部キーはこの索引を使う（別の索引を作らせない）
        if (! Schema::hasIndex('site_qrs', 'site_qrs_site_id_kitchen_id_unique')) {
            Schema::table('site_qrs', function (Blueprint $table): void {
                $table->unique(['site_id', 'kitchen_id']);
            });
        }

        // NULL（止めた QR）は一意の索引で重なってよい
        if (! Schema::hasIndex('site_qrs', 'site_qrs_token_hash_unique')) {
            Schema::table('site_qrs', function (Blueprint $table): void {
                $table->unique('token_hash');
            });
        }

        if (! Schema::hasForeignKey('site_qrs', 'site_qrs_site_id_foreign')) {
            Schema::table('site_qrs', function (Blueprint $table): void {
                $table->foreign('site_id')->references('id')->on('sites')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        if (! Schema::hasForeignKey('site_qrs', 'site_qrs_kitchen_id_foreign')) {
            Schema::table('site_qrs', function (Blueprint $table): void {
                $table->foreign('kitchen_id')->references('id')->on('kitchens')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('site_qrs');
    }
};
