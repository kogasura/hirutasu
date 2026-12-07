<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 品目ごとの 1 日の上限の個数（設計書 D-65・§6-5・§10-3・計画 docs/plan/menu-daily-limit.md の L-1）。
| NULL は上限なし、0 は売り切れ。日ごとには持たず、最新の値を受付中の全部の日に当てる。
| 列を足すだけ（Expand）。前からある行は NULL（上限なし）。前の版のコードは列を読まないので食い違わない。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    private const string CHECK = 'menu_items_daily_limit_check';

    public function up(): void
    {
        if (! Schema::hasColumn('menu_items', 'daily_limit')) {
            Schema::table('menu_items', function (Blueprint $table): void {
                $table->unsignedSmallInteger('daily_limit')->nullable()->default(null)->after('sort_order');
            });
        }

        if (! $this->hasCheck()) {
            DB::statement('ALTER TABLE menu_items ADD CONSTRAINT '.self::CHECK.' CHECK (daily_limit IS NULL OR daily_limit >= 0)');
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     * CHECK が指す列は消せないので、先に CHECK を消す。
     */
    public function down(): void
    {
        if ($this->hasCheck()) {
            DB::statement('ALTER TABLE menu_items DROP CONSTRAINT '.self::CHECK);
        }

        if (Schema::hasColumn('menu_items', 'daily_limit')) {
            Schema::table('menu_items', function (Blueprint $table): void {
                $table->dropColumn('daily_limit');
            });
        }
    }

    private function hasCheck(): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'menu_items')
            ->where('CONSTRAINT_NAME', self::CHECK)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }
};
