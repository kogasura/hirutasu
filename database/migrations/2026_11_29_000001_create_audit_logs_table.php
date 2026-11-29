<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 監査の行（設計書 §10-3）。足すだけで、書き換えない（updated_at を持たない）。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    private const string CHECK_NAME = 'audit_logs_actor_type_check';

    public function up(): void
    {
        if (! Schema::hasTable('audit_logs')) {
            Schema::create('audit_logs', function (Blueprint $table): void {
                $table->id();
                $table->string('actor_type', 20);
                // FK は付けない。実行者を 1 つの表に縛らない（Webhook・cron は人の行を持たない）
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('action', 100);
                $table->string('target_type', 50)->nullable();
                $table->string('target_id', 64)->nullable();
                $table->json('metadata')->nullable();
                $table->dateTime('created_at', 6);
            });
        }

        if (! Schema::hasIndex('audit_logs', 'audit_logs_target_type_target_id_index')) {
            Schema::table('audit_logs', function (Blueprint $table): void {
                $table->index(['target_type', 'target_id']);
            });
        }

        if (! Schema::hasIndex('audit_logs', 'audit_logs_created_at_index')) {
            Schema::table('audit_logs', function (Blueprint $table): void {
                $table->index('created_at');
            });
        }

        // MySQL の ENUM は使わない。VARCHAR と CHECK にする（値を足すときは CHECK を作り直す）
        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'audit_logs')
            ->where('CONSTRAINT_NAME', self::CHECK_NAME)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();

        if (! $hasCheck) {
            DB::statement(
                'ALTER TABLE audit_logs ADD CONSTRAINT '.self::CHECK_NAME
                ." CHECK (actor_type IN ('OPERATOR','KITCHEN_OWNER','GUEST','WEBHOOK','CRON'))"
            );
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
