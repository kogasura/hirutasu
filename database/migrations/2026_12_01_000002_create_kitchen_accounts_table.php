<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 店のオーナーのログイン（設計書 §10-3・§11-4）。guard は kitchen。
| 1 店にオーナー 1 人・消していない行でメールが一意を、生成列と一意の索引で守る（§10-4。MySQL に部分索引は無い）。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('kitchen_accounts')) {
            Schema::create('kitchen_accounts', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('kitchen_id');
                // ログインに使うので平文
                $table->string('email', 254);
                $table->string('password', 255);
                // PII の暗号文
                $table->text('owner_name_enc')->nullable();
                $table->text('owner_phone_enc')->nullable();
                $table->string('remember_token', 100)->nullable();
                // 登録のときの同意の記録
                $table->string('consent_version', 20);
                $table->dateTime('consent_at', 6);
                $table->dateTime('disabled_at', 6)->nullable();
                $table->dateTime('deleted_at', 6)->nullable();
                $table->dateTime('last_login_at', 6)->nullable();
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);
                // 消した行は NULL になる。NULL は一意の索引で重なってよい
                $table->unsignedBigInteger('active_kitchen_key')->nullable()
                    ->storedAs('IF(deleted_at IS NULL, kitchen_id, NULL)');
                $table->string('active_email_key', 254)->nullable()
                    ->storedAs('IF(deleted_at IS NULL, email, NULL)');
            });
        }

        if (! Schema::hasForeignKey('kitchen_accounts', 'kitchen_accounts_kitchen_id_foreign')) {
            Schema::table('kitchen_accounts', function (Blueprint $table): void {
                $table->foreign('kitchen_id')->references('id')->on('kitchens')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        if (! Schema::hasIndex('kitchen_accounts', 'kitchen_accounts_email_index')) {
            Schema::table('kitchen_accounts', function (Blueprint $table): void {
                $table->index('email');
            });
        }

        if (! Schema::hasIndex('kitchen_accounts', 'kitchen_accounts_active_kitchen_key_unique')) {
            Schema::table('kitchen_accounts', function (Blueprint $table): void {
                $table->unique('active_kitchen_key');
            });
        }

        if (! Schema::hasIndex('kitchen_accounts', 'kitchen_accounts_active_email_key_unique')) {
            Schema::table('kitchen_accounts', function (Blueprint $table): void {
                $table->unique('active_email_key');
            });
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('kitchen_accounts');
    }
};
