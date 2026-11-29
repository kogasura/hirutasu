<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 運営者のパスワードの再設定の broker の表（設計書 §10-3・§11-5）。Laravel の password_reset_tokens と同じ形。
| ただし created_at は、ほかの日時の列にそろえて DATETIME(6) にする。
| やり直しても落ちないように、表があれば作らない。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operator_password_reset_tokens')) {
            return;
        }

        Schema::create('operator_password_reset_tokens', function (Blueprint $table): void {
            $table->string('email', 254)->primary();
            $table->string('token', 255);
            $table->dateTime('created_at', 6)->nullable();
        });
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('operator_password_reset_tokens');
    }
};
