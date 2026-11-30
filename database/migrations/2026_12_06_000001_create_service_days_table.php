<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| お弁当の日（設計書 §10-3・§5-3・§12-1）。店の持ち物で、kitchen_id を持つ（§11-2 の 1）。
| 行は、その日の最初の注文の作成で作る（手で開く操作は作らない・Q-02）。この行が、その店のその日の注文・支払い・取消・締めのロックの的。
| service_date は JST の日付（DATE）。cutoff_at は締切の時刻（UTC）で、行を作るときに焼き込む（§6-5）。
| 状態は OPEN → CLOSED → DISPATCHED だけで、逆へ戻さない（App\Domain\ServiceDay\ServiceDayStatus）。
| 一意 (id, kitchen_id) は、orders などの複合 FK の相手になる（店をまたがせない・§11-2 の 6）。
| status は utf8mb4_0900_bin にする。大文字と小文字・後ろの空白を CHECK が見分ける（kitchens と同じ）。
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
        'service_days_status_check' => "status IN ('OPEN','CLOSED','DISPATCHED')",
    ];

    public function up(): void
    {
        if (! Schema::hasTable('service_days')) {
            Schema::create('service_days', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('kitchen_id');
                $table->date('service_date');
                $table->string('status', 20)->collation('utf8mb4_0900_bin')->default('OPEN');
                $table->dateTime('cutoff_at', 6);
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);
            });
        }

        // 複合 FK の相手。MySQL 8.4 は相手の列に一意の索引が要る
        if (! Schema::hasIndex('service_days', 'service_days_id_kitchen_id_unique')) {
            Schema::table('service_days', function (Blueprint $table): void {
                $table->unique(['id', 'kitchen_id']);
            });
        }

        // 外部キーより先に置く。kitchen_id の外部キーはこの索引を使う（別の索引を作らせない）
        if (! Schema::hasIndex('service_days', 'service_days_kitchen_id_service_date_unique')) {
            Schema::table('service_days', function (Blueprint $table): void {
                $table->unique(['kitchen_id', 'service_date']);
            });
        }

        if (! Schema::hasForeignKey('service_days', 'service_days_kitchen_id_foreign')) {
            Schema::table('service_days', function (Blueprint $table): void {
                $table->foreign('kitchen_id')->references('id')->on('kitchens')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        foreach (self::CHECKS as $name => $expression) {
            $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', 'service_days')
                ->where('CONSTRAINT_NAME', $name)
                ->where('CONSTRAINT_TYPE', 'CHECK')
                ->exists();

            if (! $hasCheck) {
                DB::statement('ALTER TABLE service_days ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
            }
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('service_days');
    }
};
