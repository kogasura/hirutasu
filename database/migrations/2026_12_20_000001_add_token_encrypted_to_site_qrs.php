<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 現場 × 店の QR に、暗号化した URL のトークンを持つ列を足す（設計書 D-86・admin-design QR-6・§10-3）。
| 札を後から開くために使う。暗号化は Laravel の暗号化（APP_KEY・SiteQr の encrypted の cast）。平文は置かない。
| 列を足すだけ（Expand）。前の版のコードはこの列を書かないので NULL を許す。今ある行は NULL のまま（平文が残っていないので埋められない・札を開けない・QR-7）。
| MySQL の DDL はトランザクションに入らないので、やり直しても落ちない形にする（列があれば足さない）。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('site_qrs', 'token_encrypted')) {
            return;
        }

        Schema::table('site_qrs', function (Blueprint $table): void {
            $table->text('token_encrypted')->nullable()->after('token_hash');
        });
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        if (Schema::hasColumn('site_qrs', 'token_encrypted')) {
            Schema::table('site_qrs', function (Blueprint $table): void {
                $table->dropColumn('token_encrypted');
            });
        }
    }
};
