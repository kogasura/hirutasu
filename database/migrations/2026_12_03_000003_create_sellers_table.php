<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 売り手の版（設計書 §10-3・§6-1 O-12・D-27・D-32）。追記だけで、行を書き換えずに版を足す。だから updated_at を持たない。
| 表記・承諾の通知・領収書はこの表から出す。使うのは valid_from が今と同じか前の、いちばん新しい版。
| トライアル（M5）の間は屋号とメールだけの版でよいので、legal_name・notice_address・notice_phone は NULL 可。
| stripe_account_id は M2 の間は NULL 可。M3 で注文を作るときに必須にする。
| address_mode は utf8mb4_0900_bin にする。大文字と小文字・後ろの空白を CHECK が見分ける。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    private const string CHECK_NAME = 'sellers_address_mode_check';

    public function up(): void
    {
        if (! Schema::hasTable('sellers')) {
            Schema::create('sellers', function (Blueprint $table): void {
                $table->id();
                // 戸籍上の氏名（法人のときは名前）
                $table->string('legal_name', 100)->nullable();
                // 屋号
                $table->string('trade_name', 100);
                // 運営統括責任者
                $table->string('supervisor_name', 100)->nullable();
                // 法人のときの代表者
                $table->string('representative_name', 100)->nullable();
                // 住所と電話を表記に出すか、請求があったら出すか
                $table->string('address_mode', 20)->collation('utf8mb4_0900_bin');
                // 承諾の通知に必ず出す実際の値
                $table->string('notice_address', 255)->nullable();
                $table->string('notice_phone', 20)->nullable();
                $table->string('email', 254);
                // 適格請求書の登録番号（登録していない間は NULL）
                $table->string('invoice_registration_no', 20)->nullable();
                $table->string('stripe_account_id', 255)->nullable();
                $table->dateTime('valid_from', 6);
                $table->dateTime('created_at', 6);
            });
        }

        // 今の版を引く
        if (! Schema::hasIndex('sellers', 'sellers_valid_from_index')) {
            Schema::table('sellers', function (Blueprint $table): void {
                $table->index('valid_from');
            });
        }

        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'sellers')
            ->where('CONSTRAINT_NAME', self::CHECK_NAME)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();

        if (! $hasCheck) {
            DB::statement(
                'ALTER TABLE sellers ADD CONSTRAINT '.self::CHECK_NAME." CHECK (address_mode IN ('SHOWN','ON_REQUEST'))"
            );
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('sellers');
    }
};
