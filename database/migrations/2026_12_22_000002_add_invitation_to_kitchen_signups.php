<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 運営者がお店を招待した行を、登録のリンクの表（kitchen_signups）に持つ（Expand だけ）。
| - invited_by_operator_id: 招待した運営者。自分で登録した行は NULL。
| - kitchen_name: 招待のときに入れた店名（kitchens.name と同じ 100 字）。無ければ NULL。
| - consent_version・consent_at: NULL を許す。招待の行は、同意をまだ取っていない（パスワードを決めるときに取る）。
| 前の版のコードは同意の 2 列に必ず値を書き、足した列は書かないので、そのまま動く。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    private const string FOREIGN_KEY = 'kitchen_signups_invited_by_operator_id_foreign';

    public function up(): void
    {
        if (! Schema::hasColumn('kitchen_signups', 'invited_by_operator_id')) {
            Schema::table('kitchen_signups', function (Blueprint $table): void {
                $table->unsignedBigInteger('invited_by_operator_id')->nullable();
            });
        }

        if (! Schema::hasColumn('kitchen_signups', 'kitchen_name')) {
            Schema::table('kitchen_signups', function (Blueprint $table): void {
                $table->string('kitchen_name', 100)->nullable();
            });
        }

        if (! $this->nullable('consent_version')) {
            Schema::table('kitchen_signups', function (Blueprint $table): void {
                $table->string('consent_version', 20)->nullable()->change();
            });
        }

        if (! $this->nullable('consent_at')) {
            Schema::table('kitchen_signups', function (Blueprint $table): void {
                $table->dateTime('consent_at', 6)->nullable()->change();
            });
        }

        if (! Schema::hasForeignKey('kitchen_signups', self::FOREIGN_KEY)) {
            Schema::table('kitchen_signups', function (Blueprint $table): void {
                $table->foreign('invited_by_operator_id', self::FOREIGN_KEY)->references('id')->on('operators')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     * NOT NULL に戻す前に、同意の無い行（招待の行）を消す。
     */
    public function down(): void
    {
        if (Schema::hasForeignKey('kitchen_signups', self::FOREIGN_KEY)) {
            Schema::table('kitchen_signups', function (Blueprint $table): void {
                $table->dropForeign(self::FOREIGN_KEY);
            });
        }

        DB::table('kitchen_signups')->whereNull('consent_version')->orWhereNull('consent_at')->delete();

        Schema::table('kitchen_signups', function (Blueprint $table): void {
            $table->string('consent_version', 20)->change();
            $table->dateTime('consent_at', 6)->change();
        });

        foreach (['invited_by_operator_id', 'kitchen_name'] as $column) {
            if (Schema::hasColumn('kitchen_signups', $column)) {
                Schema::table('kitchen_signups', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }

    /** kitchen_signups の列が NULL を許すか */
    private function nullable(string $column): bool
    {
        return DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'kitchen_signups')
            ->where('COLUMN_NAME', $column)
            ->value('IS_NULLABLE') === 'YES';
    }
};
