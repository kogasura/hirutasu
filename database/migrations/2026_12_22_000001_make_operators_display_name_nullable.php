<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| operators.display_name に NULL を許す。列は消さない（運営者のユーザー名として使う・D-94）。
| ユーザー名をまだ決めていない人は NULL。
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
