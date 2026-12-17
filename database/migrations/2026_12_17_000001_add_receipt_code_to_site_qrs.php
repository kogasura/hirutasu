<?php

declare(strict_types=1);

use App\Domain\Site\ReceiptCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 現場 × 店の QR に、受取番号の記号を足す（設計書 §10-3・D-80）。「A-0123」の A。今ある行には、作った順に配る。
| 同じ店の中と、同じ現場の中で重ならない（一意 2 本）。全体では重なってよい。
| 列を足すだけ（Expand）。前の版のコードは記号を書かないので NULL を許す。NULL は一意の索引で重なってよい。
| MySQL の DDL はトランザクションに入らないので、途中で落ちても、やり直せば残りを足す形にする（記号は NULL の行にだけ配る）。
*/
return new class extends Migration
{
    private const array UNIQUES = [
        'site_qrs_site_id_receipt_code_unique' => ['site_id', 'receipt_code'],
        'site_qrs_kitchen_id_receipt_code_unique' => ['kitchen_id', 'receipt_code'],
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('site_qrs', 'receipt_code')) {
            Schema::table('site_qrs', function (Blueprint $table): void {
                $table->string('receipt_code', 4)->charset('ascii')->collation('ascii_bin')->nullable()->after('kitchen_id');
            });
        }

        foreach (self::UNIQUES as $name => $columns) {
            if (! Schema::hasIndex('site_qrs', $name)) {
                Schema::table('site_qrs', function (Blueprint $table) use ($name, $columns): void {
                    $table->unique($columns, $name);
                });
            }
        }

        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');

        foreach (DB::table('site_qrs')->whereNull('receipt_code')->orderBy('id')->get(['id', 'site_id', 'kitchen_id']) as $qr) {
            /** @var list<string> $used */
            $used = DB::table('site_qrs')
                ->whereNotNull('receipt_code')
                ->where(fn ($query) => $query->where('site_id', $qr->site_id)->orWhere('kitchen_id', $qr->kitchen_id))
                ->pluck('receipt_code')
                ->all();

            DB::table('site_qrs')->where('id', $qr->id)->update(['receipt_code' => ReceiptCode::next($used), 'updated_at' => $now]);
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        // kitchen_id の外部キーが使う索引を先に戻す（無いと一意の索引を消せない）
        if (! Schema::hasIndex('site_qrs', ['kitchen_id'])) {
            Schema::table('site_qrs', function (Blueprint $table): void {
                $table->index('kitchen_id', 'site_qrs_kitchen_id_foreign');
            });
        }

        foreach (array_keys(self::UNIQUES) as $name) {
            if (Schema::hasIndex('site_qrs', $name)) {
                Schema::table('site_qrs', function (Blueprint $table) use ($name): void {
                    $table->dropUnique($name);
                });
            }
        }

        if (Schema::hasColumn('site_qrs', 'receipt_code')) {
            Schema::table('site_qrs', function (Blueprint $table): void {
                $table->dropColumn('receipt_code');
            });
        }
    }
};
