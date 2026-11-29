<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 店（設計書 §10-3・§5-3）。いまは認証に要る列だけ。残りの列は後の PR で足す。
| 行はオーナーがパスワードを決めたときに DRAFT で作る（§11-4）。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
| status と approved_via は utf8mb4_0900_bin にする。大文字と小文字・後ろの空白を CHECK が見分ける。
| （ascii_bin や utf8mb4_unicode_ci は後ろの空白を無視して比べるので、'DRAFT ' が通ってしまう）
*/
return new class extends Migration
{
    /**
     * MySQL の ENUM は使わない。VARCHAR と CHECK にする（値を足すときは CHECK を作り直す）。
     *
     * @var array<string, string>
     */
    private const array CHECKS = [
        'kitchens_status_check' => "status IN ('DRAFT','PENDING_REVIEW','APPROVED','REJECTED','SUSPENDED')",
        'kitchens_approved_via_check' => "approved_via IS NULL OR approved_via IN ('AUTO','OPERATOR')",
        // 公開できるのは認めた店だけ。止めても published_at は触らない
        'kitchens_published_status_check' => "published_at IS NULL OR status IN ('APPROVED','SUSPENDED')",
        // 止めた店だけが suspended_at を持つ
        'kitchens_suspended_check' => "(status = 'SUSPENDED') = (suspended_at IS NOT NULL)",
        // 認めた店は、どう認めたかを持つ
        'kitchens_approved_status_check' => "status NOT IN ('APPROVED','SUSPENDED') OR approved_via IS NOT NULL",
    ];

    public function up(): void
    {
        if (! Schema::hasTable('kitchens')) {
            Schema::create('kitchens', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 100)->default('');
                $table->string('status', 20)->collation('utf8mb4_0900_bin')->default('DRAFT');
                $table->string('approved_via', 10)->collation('utf8mb4_0900_bin')->nullable();
                $table->dateTime('published_at', 6)->nullable();
                $table->dateTime('suspended_at', 6)->nullable();
                // 最初はログインのメール
                $table->string('notify_email', 254);
                $table->dateTime('deleted_at', 6)->nullable();
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);
            });
        }

        if (! Schema::hasIndex('kitchens', 'kitchens_status_index')) {
            Schema::table('kitchens', function (Blueprint $table): void {
                $table->index('status');
            });
        }

        foreach (self::CHECKS as $name => $expression) {
            $this->addCheckIfMissing($name, $expression);
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('kitchens');
    }

    private function addCheckIfMissing(string $name, string $expression): void
    {
        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'kitchens')
            ->where('CONSTRAINT_NAME', $name)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();

        if (! $hasCheck) {
            DB::statement('ALTER TABLE kitchens ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
        }
    }
};
