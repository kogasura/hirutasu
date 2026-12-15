<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 届けた記録（設計書 K-11・§10-3）。お弁当の日 × 現場で 1 行。行があれば「届けました」を押した後。取り消すと行を消す（前後は監査に残る）。
| 複合 FK を 2 本持ち、ほかの店のお弁当の日と、この店の QR が無い現場を入れない（§11-2 の 6）。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('kitchen_deliveries')) {
            Schema::create('kitchen_deliveries', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('service_day_id');
                $table->unsignedBigInteger('kitchen_id');
                $table->unsignedBigInteger('site_id');
                $table->dateTime('delivered_at', 6);
                // 押したオーナー（kitchen_accounts.id）
                $table->unsignedBigInteger('delivered_by');
            });
        }

        // 外部キーより先に置く。外部キーはこの索引を使う（別の索引を作らせない）
        foreach ([['service_day_id', 'kitchen_id'], ['site_id', 'kitchen_id'], ['delivered_by']] as $columns) {
            if (! Schema::hasIndex('kitchen_deliveries', $columns)) {
                Schema::table('kitchen_deliveries', function (Blueprint $table) use ($columns): void {
                    $table->index($columns);
                });
            }
        }

        if (! Schema::hasIndex('kitchen_deliveries', ['service_day_id', 'site_id'], 'unique')) {
            Schema::table('kitchen_deliveries', function (Blueprint $table): void {
                $table->unique(['service_day_id', 'site_id']);
            });
        }

        if (! Schema::hasForeignKey('kitchen_deliveries', ['service_day_id', 'kitchen_id'])) {
            Schema::table('kitchen_deliveries', function (Blueprint $table): void {
                $table->foreign(['service_day_id', 'kitchen_id'])->references(['id', 'kitchen_id'])->on('service_days')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        if (! Schema::hasForeignKey('kitchen_deliveries', ['site_id', 'kitchen_id'])) {
            Schema::table('kitchen_deliveries', function (Blueprint $table): void {
                $table->foreign(['site_id', 'kitchen_id'])->references(['site_id', 'kitchen_id'])->on('site_qrs')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        if (! Schema::hasForeignKey('kitchen_deliveries', ['delivered_by'])) {
            Schema::table('kitchen_deliveries', function (Blueprint $table): void {
                $table->foreign('delivered_by')->references('id')->on('kitchen_accounts')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('kitchen_deliveries');
    }
};
