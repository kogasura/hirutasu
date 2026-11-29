<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 店の残りの列（設計書 §10-3・§6-2 K-3・K-7・K-9・§6-1 O-21）。列を足すだけ（Expand）。前の版のコードでも動く。
| 前からある行には、営業する曜日（月〜金）と写真の枠（50 枚）の既定が入る。ほかの列は NULL。
| 取り決め・許可・保険の 5 列は NULL 可（D-39）。必須を見るのは QR の発行の関門だけ。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする。
*/
return new class extends Migration
{
    /**
     * @var array<string, string>
     */
    private const array CHECKS = [
        // 都道府県は JIS のコード（1〜47）
        'kitchens_prefecture_check' => 'prefecture IS NULL OR prefecture BETWEEN 1 AND 47',
        // 月＝1・火＝2・水＝4・木＝8・金＝16・土＝32・日＝64 のビットの和
        'kitchens_business_weekdays_check' => 'business_weekdays BETWEEN 0 AND 127',
    ];

    public function up(): void
    {
        $columns = $this->columns();
        $missing = array_diff_key($columns, array_flip(Schema::getColumnListing('kitchens')));

        if ($missing !== []) {
            Schema::table('kitchens', function (Blueprint $table) use ($missing): void {
                foreach ($missing as $add) {
                    $add($table);
                }
            });
        }

        foreach (self::CHECKS as $name => $expression) {
            if (! $this->hasCheck($name)) {
                DB::statement('ALTER TABLE kitchens ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
            }
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     * CHECK が指す列は消せないので、先に CHECK を消す。
     */
    public function down(): void
    {
        foreach (array_keys(self::CHECKS) as $name) {
            if ($this->hasCheck($name)) {
                DB::statement('ALTER TABLE kitchens DROP CONSTRAINT '.$name);
            }
        }

        $present = array_values(array_intersect(array_keys($this->columns()), Schema::getColumnListing('kitchens')));

        if ($present !== []) {
            Schema::table('kitchens', function (Blueprint $table) use ($present): void {
                $table->dropColumn($present);
            });
        }
    }

    /**
     * 足す列（列名 => 足し方）。
     *
     * @return array<string, Closure(Blueprint): void>
     */
    private function columns(): array
    {
        return [
            // お店の情報（K-3）。公開する店の連絡先なので平文
            'prefecture' => function (Blueprint $table): void {
                $table->unsignedTinyInteger('prefecture')->nullable();
            },
            'address' => function (Blueprint $table): void {
                $table->string('address', 255)->nullable();
            },
            'phone' => function (Blueprint $table): void {
                $table->string('phone', 20)->nullable();
            },
            'hours' => function (Blueprint $table): void {
                $table->string('hours', 100)->nullable();
            },
            // 表示の文字だけ。休業日と締めにつながない
            'closed_days_text' => function (Blueprint $table): void {
                $table->string('closed_days_text', 100)->nullable();
            },
            'intro' => function (Blueprint $table): void {
                $table->text('intro')->nullable();
            },
            // 発注の知らせの写しの宛先
            'notify_emails_cc' => function (Blueprint $table): void {
                $table->json('notify_emails_cc')->nullable();
            },
            // 営業する曜日（K-9・Q-04）。既定は月〜金
            'business_weekdays' => function (Blueprint $table): void {
                $table->unsignedTinyInteger('business_weekdays')->default(31);
            },
            // 写真の枠（Q-25）
            'image_quota' => function (Blueprint $table): void {
                $table->unsignedSmallInteger('image_quota')->default(50);
            },
            // 取り決め・許可・保険（O-21・D-39）。運営者だけが入れる
            'permit_no' => function (Blueprint $table): void {
                $table->string('permit_no', 50)->nullable();
            },
            'permit_expires_on' => function (Blueprint $table): void {
                $table->date('permit_expires_on')->nullable();
            },
            'agreement_version' => function (Blueprint $table): void {
                $table->string('agreement_version', 20)->nullable();
            },
            'agreement_signed_at' => function (Blueprint $table): void {
                $table->date('agreement_signed_at')->nullable();
            },
            'insurance_confirmed_at' => function (Blueprint $table): void {
                $table->date('insurance_confirmed_at')->nullable();
            },
        ];
    }

    private function hasCheck(string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'kitchens')
            ->where('CONSTRAINT_NAME', $name)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }
};
