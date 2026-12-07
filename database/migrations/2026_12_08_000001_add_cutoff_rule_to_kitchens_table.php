<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 店ごとの締切の決まり（D-67・計画 docs/plan/shop-cutoff.md の C-1）。お弁当の日の何日前の、JST の 0:00 から何分の時刻か。
| 列を足すだけ（Expand）。前からある行は既定の前日 12:00（1 日前・720 分）で、今と同じ締切になる。前の版のコードは列を読まないので食い違わない。
| 範囲は CutoffRule と同じ（0〜2 日前・6:00〜20:00 の 30 分ごと）。範囲を変えるときは CHECK を作り直す。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    /**
     * @var array<string, string>
     */
    private const array CHECKS = [
        'kitchens_cutoff_days_before_check' => 'cutoff_days_before BETWEEN 0 AND 2',
        'kitchens_cutoff_minute_check' => 'cutoff_minute BETWEEN 360 AND 1200 AND MOD(cutoff_minute, 30) = 0',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('kitchens', 'cutoff_days_before')) {
            Schema::table('kitchens', function (Blueprint $table): void {
                $table->unsignedTinyInteger('cutoff_days_before')->default(1)->after('business_weekdays');
            });
        }

        if (! Schema::hasColumn('kitchens', 'cutoff_minute')) {
            Schema::table('kitchens', function (Blueprint $table): void {
                $table->unsignedSmallInteger('cutoff_minute')->default(720)->after('cutoff_days_before');
            });
        }

        foreach (self::CHECKS as $name => $expression) {
            if (! $this->hasCheck($name)) {
                DB::statement('ALTER TABLE kitchens ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
            }
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     * CHECK が指す列は消せないので、先に CHECK を消す。
     */
    public function down(): void
    {
        foreach (array_keys(self::CHECKS) as $name) {
            if ($this->hasCheck($name)) {
                DB::statement('ALTER TABLE kitchens DROP CONSTRAINT '.$name);
            }
        }

        foreach (['cutoff_minute', 'cutoff_days_before'] as $column) {
            if (Schema::hasColumn('kitchens', $column)) {
                Schema::table('kitchens', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }

    private function hasCheck(string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'kitchens')
            ->where('CONSTRAINT_NAME', $name)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }
};
