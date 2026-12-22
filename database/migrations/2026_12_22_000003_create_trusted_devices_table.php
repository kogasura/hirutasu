<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 信じた端末（設計書 §10-3・§10-5・D-102）。新しい端末でパスワードが合うと、メールの確認コードを聞く。
| コードが合った（またはメールのリンクで本人と分かった）ブラウザを 1 行で持ち、次からはコードを聞かない。
| 行の持ち主は、店のオーナーのログインか運営者のどちらか 1 つ（CHECK）。DB の外部キーで持ち主を守る（§11-2 の 6）。
| token_hash は端末の cookie のトークンの HMAC（Tokens::hash）。大文字と小文字を分けて比べるため ascii_bin にする。
| 期限の列は持たない。生きているかは last_used_at と config の日数（hirutasu.login_code.device_days）で決める。
| IP・ユーザーエージェント・端末の名前は持たない。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    private const string CHECK = 'trusted_devices_owner_check';

    public function up(): void
    {
        if (! Schema::hasTable('trusted_devices')) {
            Schema::create('trusted_devices', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('kitchen_account_id')->nullable();
                $table->unsignedBigInteger('operator_id')->nullable();
                $table->char('token_hash', 64)->charset('ascii')->collation('ascii_bin');
                $table->dateTime('last_used_at', 6);
                $table->dateTime('created_at', 6);
            });
        }

        if (! Schema::hasIndex('trusted_devices', ['token_hash'], 'unique')) {
            Schema::table('trusted_devices', function (Blueprint $table): void {
                $table->unique(['token_hash']);
            });
        }

        // 外部キーより先に置く。外部キーはこの索引の頭を使う（別の索引を作らせない）。上限で古い順に消すときにも使う
        foreach (['kitchen_account_id', 'operator_id'] as $column) {
            if (! Schema::hasIndex('trusted_devices', [$column, 'last_used_at'])) {
                Schema::table('trusted_devices', function (Blueprint $table) use ($column): void {
                    $table->index([$column, 'last_used_at']);
                });
            }
        }

        if (! Schema::hasForeignKey('trusted_devices', ['kitchen_account_id'])) {
            Schema::table('trusted_devices', function (Blueprint $table): void {
                $table->foreign('kitchen_account_id')->references('id')->on('kitchen_accounts')
                    ->cascadeOnDelete()->restrictOnUpdate();
            });
        }

        if (! Schema::hasForeignKey('trusted_devices', ['operator_id'])) {
            Schema::table('trusted_devices', function (Blueprint $table): void {
                $table->foreign('operator_id')->references('id')->on('operators')
                    ->cascadeOnDelete()->restrictOnUpdate();
            });
        }

        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'trusted_devices')
            ->where('CONSTRAINT_NAME', self::CHECK)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();

        if (! $hasCheck) {
            // 持ち主はどちらか 1 つだけ
            DB::statement('ALTER TABLE trusted_devices ADD CONSTRAINT '.self::CHECK
                .' CHECK ((kitchen_account_id IS NULL) <> (operator_id IS NULL))');
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('trusted_devices');
    }
};
