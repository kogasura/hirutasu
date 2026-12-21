<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 発注の知らせ（店×お弁当の日で 1 通）を試した印（設計書 §10-3・§6-4 S-1）。お弁当の日 1 つに 1 行（service_day_id の一意が二重に送らない最後の砦）。
| 行は締め（OPEN→CLOSED）と同じ tx で書く。送る前は UNKNOWN、送れたら SENT（dispatched_at を入れる）、送れなければ FAILED。
| PAID の注文が無い日は SKIPPED（送らない）。自動で送れる時を過ぎた日は TOO_LATE（日は OPEN のまま・アラートを 1 回だけ出す）。
| 複合 FK で、ほかの店のお弁当の日を指させない（§11-2 の 6）。
| mail_status は utf8mb4_0900_bin にする。大文字と小文字・後ろの空白を CHECK が見分ける（service_days と同じ）。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    /**
     * MySQL の ENUM は使わない。VARCHAR と CHECK にする（値を足すときは CHECK を作り直す）。
     *
     * @var array<string, string>
     */
    private const array CHECKS = [
        'dispatches_mail_status_check' => "mail_status IN ('UNKNOWN','SENT','FAILED','SKIPPED','TOO_LATE')",
        // 送れた印と送れた時刻をそろえる
        'dispatches_dispatched_at_check' => "(mail_status = 'SENT') = (dispatched_at IS NOT NULL)",
    ];

    public function up(): void
    {
        if (! Schema::hasTable('dispatches')) {
            Schema::create('dispatches', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('service_day_id');
                $table->unsignedBigInteger('kitchen_id');
                $table->string('mail_status', 20)->collation('utf8mb4_0900_bin');
                $table->dateTime('attempted_at', 6);
                $table->dateTime('dispatched_at', 6)->nullable();
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);
            });
        }

        if (! Schema::hasIndex('dispatches', ['service_day_id'], 'unique')) {
            Schema::table('dispatches', function (Blueprint $table): void {
                $table->unique(['service_day_id']);
            });
        }

        // 外部キーより先に置く。外部キーはこの索引を使う（別の索引を作らせない）
        if (! Schema::hasIndex('dispatches', ['service_day_id', 'kitchen_id'])) {
            Schema::table('dispatches', function (Blueprint $table): void {
                $table->index(['service_day_id', 'kitchen_id']);
            });
        }

        if (! Schema::hasForeignKey('dispatches', ['service_day_id', 'kitchen_id'])) {
            Schema::table('dispatches', function (Blueprint $table): void {
                $table->foreign(['service_day_id', 'kitchen_id'])->references(['id', 'kitchen_id'])->on('service_days')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        foreach (self::CHECKS as $name => $expression) {
            $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', 'dispatches')
                ->where('CONSTRAINT_NAME', $name)
                ->where('CONSTRAINT_TYPE', 'CHECK')
                ->exists();

            if (! $hasCheck) {
                DB::statement('ALTER TABLE dispatches ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
            }
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('dispatches');
    }
};
