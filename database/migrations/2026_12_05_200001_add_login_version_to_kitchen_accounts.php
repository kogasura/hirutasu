<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| オーナーのログインの版（設計書 §6-1 O-7）。列を足すだけ（Expand）。前の版のコードでも動く。
| ログインのときにセッションへ写し、要求のたびに照らす（App\Auth\KitchenLoginVersion）。
| ログインを止めたとき・パスワードを決め直したときに 1 つ上げ、前からのセッションを切る。前からある行は 0。
| MySQL の DDL はトランザクションに入らないので、やり直しても落ちない形にする（列があれば足さない）。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('kitchen_accounts', 'login_version')) {
            Schema::table('kitchen_accounts', function (Blueprint $table): void {
                $table->unsignedInteger('login_version')->default(0)->after('remember_token');
            });
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        if (Schema::hasColumn('kitchen_accounts', 'login_version')) {
            Schema::table('kitchen_accounts', function (Blueprint $table): void {
                $table->dropColumn('login_version');
            });
        }
    }
};
