<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 登録のリンク（設計書 §10-3・§11-4）。登録で 1 行。使ったら used_at を立てる。書き換えないので updated_at を持たない。
| トークンは DB にハッシュだけを置く。大文字と小文字を分けて比べるため ascii_bin にする。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    private const string CHECK_NAME = 'kitchen_signups_expires_check';

    public function up(): void
    {
        if (! Schema::hasTable('kitchen_signups')) {
            Schema::create('kitchen_signups', function (Blueprint $table): void {
                $table->id();
                $table->string('email', 254);
                $table->char('token_hash', 64)->charset('ascii')->collation('ascii_bin');
                // 同意のチェックの後だけ行を作る
                $table->string('consent_version', 20);
                $table->dateTime('consent_at', 6);
                $table->dateTime('expires_at', 6);
                $table->dateTime('used_at', 6)->nullable();
                $table->dateTime('created_at', 6);
            });
        }

        if (! Schema::hasIndex('kitchen_signups', 'kitchen_signups_email_index')) {
            Schema::table('kitchen_signups', function (Blueprint $table): void {
                $table->index('email');
            });
        }

        if (! Schema::hasIndex('kitchen_signups', 'kitchen_signups_token_hash_unique')) {
            Schema::table('kitchen_signups', function (Blueprint $table): void {
                $table->unique('token_hash');
            });
        }

        // 期限切れの行を片付けで探す
        if (! Schema::hasIndex('kitchen_signups', 'kitchen_signups_expires_at_index')) {
            Schema::table('kitchen_signups', function (Blueprint $table): void {
                $table->index('expires_at');
            });
        }

        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'kitchen_signups')
            ->where('CONSTRAINT_NAME', self::CHECK_NAME)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();

        if (! $hasCheck) {
            DB::statement(
                'ALTER TABLE kitchen_signups ADD CONSTRAINT '.self::CHECK_NAME.' CHECK (expires_at > created_at)'
            );
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('kitchen_signups');
    }
};
