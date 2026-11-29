<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| audit_logs.actor_type を utf8mb4_0900_bin にする。大文字と小文字・後ろの空白を CHECK が見分ける。
| （今の utf8mb4_unicode_ci は 'operator' や 'OPERATOR ' を CHECK に通してしまう）
| やり直しても落ちないように、今の照合を見てから変える。
*/
return new class extends Migration
{
    private const string COLLATION = 'utf8mb4_0900_bin';

    public function up(): void
    {
        if ($this->collation() === self::COLLATION) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->string('actor_type', 20)->collation(self::COLLATION)->change();
        });
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     * 照合を表の既定に戻す。
     */
    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->string('actor_type', 20)->change();
        });
    }

    private function collation(): ?string
    {
        $collation = DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'audit_logs')
            ->where('COLUMN_NAME', 'actor_type')
            ->value('COLLATION_NAME');

        return is_string($collation) ? $collation : null;
    }
};
