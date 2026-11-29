<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 運営者（設計書 §10-3・§11-5）。guard は operator。最初の 1 人は artisan、後は招待で作る。
| 招待の行は使えないパスワードで作り、パスワードを決めたときに password_set_at を立てる。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('operators')) {
            Schema::create('operators', function (Blueprint $table): void {
                $table->id();
                $table->string('email', 254);
                $table->string('password', 255);
                $table->dateTime('password_set_at', 6)->nullable();
                $table->dateTime('disabled_at', 6)->nullable();
                $table->dateTime('last_login_at', 6)->nullable();
                $table->string('remember_token', 100)->nullable();
                $table->string('display_name', 50);
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);
            });
        }

        if (! Schema::hasIndex('operators', 'operators_email_unique')) {
            Schema::table('operators', function (Blueprint $table): void {
                $table->unique('email');
            });
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('operators');
    }
};
