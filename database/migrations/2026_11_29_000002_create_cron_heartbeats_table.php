<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 定期実行の心拍（設計書 §9-6・§10-3）。定期実行ごとに 1 行で、最後に成功した時刻（UTC）を持つ。
| やり直しても落ちないように、表があれば作らない。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cron_heartbeats')) {
            return;
        }

        Schema::create('cron_heartbeats', function (Blueprint $table): void {
            $table->string('name', 64)->primary();
            $table->dateTime('last_success_at', 6);
        });
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('cron_heartbeats');
    }
};
