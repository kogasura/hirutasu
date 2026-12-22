<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 運営者の表示名（operators.display_name）をやめる（Expand-Contract の 1 本目）。列は消さずに NULL を許すだけ。
| 新しいコードは表示名を読まず、書かない（招待で NULL の行ができる）。前の版のコードは値を書くので、そのまま動く。
| 列を消すのは次の PR。
| MySQL の DDL はトランザクションに入らないので、やり直しても落ちない形にする（もう NULL を許していれば何もしない）。
*/
return new class extends Migration
{
    public function up(): void
    {
        if ($this->nullable() !== false) {
            return;
        }

        Schema::table('operators', function (Blueprint $table): void {
            $table->string('display_name', 50)->nullable()->change();
        });
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     * NOT NULL に戻す前に、NULL の行を空の字にする。
     */
    public function down(): void
    {
        if ($this->nullable() !== true) {
            return;
        }

        DB::table('operators')->whereNull('display_name')->update(['display_name' => '']);

        Schema::table('operators', function (Blueprint $table): void {
            $table->string('display_name', 50)->change();
        });
    }

    /** 列が NULL を許すか。列が無ければ null */
    private function nullable(): ?bool
    {
        $nullable = DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'operators')
            ->where('COLUMN_NAME', 'display_name')
            ->value('IS_NULLABLE');

        return is_string($nullable) ? $nullable === 'YES' : null;
    }
};
