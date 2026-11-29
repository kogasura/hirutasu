<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 店の休業日（設計書 §10-3・§6-2 K-9・Q-04）。営業しない曜日は kitchens.business_weekdays で決め、ここには祝日・臨時休業だけを持つ。
| date は JST の日付（DATE）。行は足すか消すかだけで、書き換えない。だから updated_at を持たない。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('kitchen_closures')) {
            Schema::create('kitchen_closures', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('kitchen_id');
                $table->date('date');
                $table->dateTime('created_at', 6);
            });
        }

        // 外部キーより先に置く。kitchen_id の外部キーはこの索引を使う（別の索引を作らせない）
        if (! Schema::hasIndex('kitchen_closures', 'kitchen_closures_kitchen_id_date_unique')) {
            Schema::table('kitchen_closures', function (Blueprint $table): void {
                $table->unique(['kitchen_id', 'date']);
            });
        }

        if (! Schema::hasForeignKey('kitchen_closures', 'kitchen_closures_kitchen_id_foreign')) {
            Schema::table('kitchen_closures', function (Blueprint $table): void {
                $table->foreign('kitchen_id')->references('id')->on('kitchens')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('kitchen_closures');
    }
};
