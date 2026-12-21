<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 店の取り決め・営業許可・保険の記録の 5 列を、値ごと消す（設計書 D-84・admin-design C-3・C-4 の 2 段目）。
| 使うコード（画面・QR を出す前の関門・model の cast）は、前の版で先に外して出してある（Contract だけ・追加と混ぜない）。
| 前の版のコードはこの 5 列を読まず書かないので、列が無くても動く。
| MySQL の DDL はトランザクションに入らないので、やり直しても落ちない形にする（ある列だけを 1 本の ALTER で消す）。
*/
return new class extends Migration
{
    /** @var list<string> */
    private const array COLUMNS = [
        'permit_no',
        'permit_expires_on',
        'agreement_version',
        'agreement_signed_at',
        'insurance_confirmed_at',
    ];

    public function up(): void
    {
        $present = array_values(array_filter(
            self::COLUMNS,
            static fn (string $column): bool => Schema::hasColumn('kitchens', $column),
        ));

        if ($present === []) {
            return;
        }

        Schema::table('kitchens', function (Blueprint $table) use ($present): void {
            $table->dropColumn($present);
        });
    }

    /**
     * 列の形だけを戻す（消した値は戻らない）。
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::table('kitchens', function (Blueprint $table): void {
            if (! Schema::hasColumn('kitchens', 'permit_no')) {
                $table->string('permit_no', 50)->nullable();
            }
            if (! Schema::hasColumn('kitchens', 'permit_expires_on')) {
                $table->date('permit_expires_on')->nullable();
            }
            if (! Schema::hasColumn('kitchens', 'agreement_version')) {
                $table->string('agreement_version', 20)->nullable();
            }
            if (! Schema::hasColumn('kitchens', 'agreement_signed_at')) {
                $table->date('agreement_signed_at')->nullable();
            }
            if (! Schema::hasColumn('kitchens', 'insurance_confirmed_at')) {
                $table->date('insurance_confirmed_at')->nullable();
            }
        });
    }
};
