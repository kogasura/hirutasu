<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 注文に、仮押さえ（オーソリ）と確定（キャプチャ）の列を足す（D-116）。
| capture_status は支払いの届いていない行（PENDING・EXPIRED など）では NULL。captured_at は確定した時刻、capture_before は仮押さえの期限（どちらも UTC）。
| 今ある支払い済み（paid_at あり）の行は全部が即時決済なので、CAPTURED・captured_at=paid_at で埋める。決済の ID の無い見本も埋める（領収書を出せるように）。capture_status が NULL の行だけを書くので、やり直しても同じ。
| 埋めても updated_at は進めない（返金の拾い直しが updated_at を見る）。
| 列を足すだけ（Expand）。前の版のコードは 3 つとも書かないので NULL を許す。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    private const string CHECK = 'orders_capture_status_check';

    /** 締めた後の確定と、解除の頼み直しが引く索引（状態で絞り、古い順に拾う） */
    private const string INDEX = 'orders_capture_status_updated_at_index';

    public function up(): void
    {
        DB::statement('SET SESSION lock_wait_timeout = 5');

        if (! Schema::hasColumn('orders', 'capture_status')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->string('capture_status', 20)->collation('utf8mb4_0900_bin')->nullable()->after('refund_id');
            });
        }

        if (! Schema::hasColumn('orders', 'captured_at')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dateTime('captured_at', 6)->nullable()->after('capture_status');
            });
        }

        if (! Schema::hasColumn('orders', 'capture_before')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dateTime('capture_before', 6)->nullable()->after('captured_at');
            });
        }

        if (! Schema::hasIndex('orders', self::INDEX)) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->index(['capture_status', 'updated_at'], self::INDEX);
            });
        }

        if (! $this->hasCheck()) {
            DB::statement('ALTER TABLE orders ADD CONSTRAINT '.self::CHECK." CHECK (capture_status IS NULL OR capture_status IN ('AUTHORIZED','CAPTURED','CAPTURE_FAILED','RELEASING','RELEASED'))");
        }

        DB::table('orders')
            ->whereNull('capture_status')
            ->whereNotNull('paid_at')
            ->update(['capture_status' => 'CAPTURED', 'captured_at' => DB::raw('paid_at')]);
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        if ($this->hasCheck()) {
            DB::statement('ALTER TABLE orders DROP CHECK '.self::CHECK);
        }

        if (Schema::hasIndex('orders', self::INDEX)) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dropIndex(self::INDEX);
            });
        }

        foreach (['capture_before', 'captured_at', 'capture_status'] as $column) {
            if (Schema::hasColumn('orders', $column)) {
                Schema::table('orders', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }

    private function hasCheck(): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'orders')
            ->where('CONSTRAINT_NAME', self::CHECK)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }
};
