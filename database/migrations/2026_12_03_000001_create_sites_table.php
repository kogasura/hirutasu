<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 届け先の現場（設計書 §10-3・§6-1 O-1・O-1b・O-5）。運営の物で、店の id を持たない（§10-1）。
| 止めるのは stopped_at。加算額（markup）は円の整数で、現場に 1 つ。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    /**
     * MySQL の ENUM は使わない。範囲は CHECK で守る。
     *
     * @var array<string, string>
     */
    private const array CHECKS = [
        // 都道府県は JIS のコード（1〜47）
        'sites_prefecture_check' => 'prefecture BETWEEN 1 AND 47',
        // 加算額は 0〜10,000 円（O-5）
        'sites_markup_check' => 'markup BETWEEN 0 AND 10000',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('sites')) {
            Schema::create('sites', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 100);
                $table->unsignedTinyInteger('prefecture');
                $table->string('address', 255);
                // 配達の申し送り
                $table->text('delivery_note')->nullable();
                $table->unsignedInteger('markup')->default(0);
                $table->dateTime('stopped_at', 6)->nullable();
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);
            });
        }

        foreach (self::CHECKS as $name => $expression) {
            $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', 'sites')
                ->where('CONSTRAINT_NAME', $name)
                ->where('CONSTRAINT_TYPE', 'CHECK')
                ->exists();

            if (! $hasCheck) {
                DB::statement('ALTER TABLE sites ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
            }
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('sites');
    }
};
