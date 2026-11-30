<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 注文（設計書 §10-3・§5-3・§12-1）。「現場 × 店」の行で、その店と運営者だけが読む（§10-1）。kitchen_id を持つ（§11-2 の 1）。
| 複合 FK (service_day_id, kitchen_id) → service_days(id, kitchen_id) と (site_id, kitchen_id) → site_qrs(site_id, kitchen_id) で、
| 店 A の QR から店 B のお弁当の日に入れない（P-6・§11-2 の 6）。
| 受取番号はお弁当の日ごとに 1 から振る（一意 (service_day_id, receipt_no)・NULL は重なってよい）。
| 決済の ID（checkout_session_id・payment_intent_id・refund_id）と完了画面のトークンのハッシュは、一意で ascii_bin（大文字と小文字を分ける）。
| stripe_account_id は作ったときの .env の STRIPE_ACCOUNT_ID から写す（M3 の計画 A-9）。seller_id は作ったときの売り手の版。
| access_token_hash はお弁当の日から 200 日で NULL にする（§10-5）。
| 現場の控えは名前・都道府県・住所の 3 つ。都道府県も写さないと、現場の都道府県を直したとき過去の注文の住所が変わる（D-25）。
| お金と数は整数。負の値は CHECK で断る（unsigned にすると型の範囲で先に断られ、CHECK が効いているかを試せない）。
| status と refund_status は utf8mb4_0900_bin にする。大文字と小文字・後ろの空白を CHECK が見分ける（kitchens と同じ）。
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
        'orders_status_check' => "status IN ('PENDING','PAID','CANCELED','EXPIRED')",
        'orders_refund_status_check' => "refund_status IS NULL OR refund_status IN ('PENDING','SUCCEEDED','FAILED')",
        'orders_amount_check' => 'amount >= 0',
        'orders_receipt_no_check' => 'receipt_no IS NULL OR receipt_no >= 1',
        // PAID の注文は受取番号を持つ
        'orders_paid_receipt_no_check' => "status <> 'PAID' OR receipt_no IS NOT NULL",
        // 受取番号を持つのは PAID と、PAID から取り消した CANCELED だけ
        'orders_receipt_no_status_check' => "receipt_no IS NULL OR status IN ('PAID','CANCELED')",
        // 都道府県のコード（sites と同じ範囲）
        'orders_site_prefecture_snapshot_check' => 'site_prefecture_snapshot BETWEEN 1 AND 47',
    ];

    /**
     * 一意の索引（索引の名前 => 列）。決済の ID とトークンのハッシュは NULL が重なってよい。
     *
     * @var array<string, list<string>>
     */
    private const array UNIQUES = [
        'orders_service_day_id_receipt_no_unique' => ['service_day_id', 'receipt_no'],
        'orders_checkout_session_id_unique' => ['checkout_session_id'],
        'orders_payment_intent_id_unique' => ['payment_intent_id'],
        'orders_refund_id_unique' => ['refund_id'],
        'orders_access_token_hash_unique' => ['access_token_hash'],
    ];

    /**
     * 外部キーより先に置く索引（索引の名前 => 列）。外部キーはこの索引を使う（別の索引を作らせない）。
     * (service_day_id, kitchen_id, status) は、お弁当の日の注文を状態で引く索引も兼ねる。
     * (status, hold_expires_at) は 1 分ごとの片付け（S-2）が引く索引。期限切れの PENDING と、返金の拾い直し（CANCELED）を
     * status で絞る（無いと表を全部読む。orders は消さない表なので行は増え続ける・§10-5）。
     *
     * @var array<string, list<string>>
     */
    private const array INDEXES = [
        'orders_service_day_id_kitchen_id_status_index' => ['service_day_id', 'kitchen_id', 'status'],
        'orders_site_id_kitchen_id_index' => ['site_id', 'kitchen_id'],
        'orders_seller_id_index' => ['seller_id'],
        'orders_status_hold_expires_at_index' => ['status', 'hold_expires_at'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('orders')) {
            Schema::create('orders', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('service_day_id');
                $table->unsignedBigInteger('site_id');
                $table->unsignedBigInteger('kitchen_id');
                $table->string('status', 20)->collation('utf8mb4_0900_bin')->default('PENDING');
                // PENDING の期限（作った時刻＋10 分・CheckoutWindow）
                $table->dateTime('hold_expires_at', 6);
                $table->string('checkout_session_id', 255)->charset('ascii')->collation('ascii_bin')->nullable();
                // 決済を作った鍵の種類（集計で試験の注文を外す・§9-10）
                $table->boolean('livemode');
                $table->string('payment_intent_id', 255)->charset('ascii')->collation('ascii_bin')->nullable();
                $table->char('access_token_hash', 64)->charset('ascii')->collation('ascii_bin')->nullable();
                $table->integer('receipt_no')->nullable();
                // 円の整数（税込・売値の合計）
                $table->integer('amount');
                $table->string('refund_status', 20)->collation('utf8mb4_0900_bin')->nullable();
                $table->string('refund_id', 255)->charset('ascii')->collation('ascii_bin')->nullable();
                // 現場の控え（現場を直しても過去の注文が書き換わらない・D-25）。型と長さは sites と同じ。
                // 都道府県は sites と同じく住所と別の列（コード 1〜47）に写す。住所の控えに足すと 255 字に収まらない
                $table->string('site_name_snapshot', 100);
                $table->unsignedTinyInteger('site_prefecture_snapshot');
                $table->string('site_address_snapshot', 255);
                $table->unsignedBigInteger('seller_id');
                $table->string('stripe_account_id', 255)->charset('ascii')->collation('ascii_bin');
                $table->dateTime('paid_at', 6)->nullable();
                // G-2 で出した承諾の文の版。長さは kitchen_accounts.consent_version と同じ
                $table->string('notice_consent_version', 20);
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);
            });
        }

        foreach (self::INDEXES as $name => $columns) {
            if (! Schema::hasIndex('orders', $name)) {
                Schema::table('orders', function (Blueprint $table) use ($name, $columns): void {
                    $table->index($columns, $name);
                });
            }
        }

        foreach (self::UNIQUES as $name => $columns) {
            if (! Schema::hasIndex('orders', $name)) {
                Schema::table('orders', function (Blueprint $table) use ($name, $columns): void {
                    $table->unique($columns, $name);
                });
            }
        }

        // 店 A の QR から店 B のお弁当の日に入れない（相手は service_days と site_qrs の一意の索引）
        if (! Schema::hasForeignKey('orders', 'orders_service_day_id_kitchen_id_foreign')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->foreign(['service_day_id', 'kitchen_id'])->references(['id', 'kitchen_id'])->on('service_days')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        if (! Schema::hasForeignKey('orders', 'orders_site_id_kitchen_id_foreign')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->foreign(['site_id', 'kitchen_id'])->references(['site_id', 'kitchen_id'])->on('site_qrs')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        if (! Schema::hasForeignKey('orders', 'orders_seller_id_foreign')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->foreign('seller_id')->references('id')->on('sellers')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        foreach (self::CHECKS as $name => $expression) {
            $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', 'orders')
                ->where('CONSTRAINT_NAME', $name)
                ->where('CONSTRAINT_TYPE', 'CHECK')
                ->exists();

            if (! $hasCheck) {
                DB::statement('ALTER TABLE orders ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
            }
        }
    }

    /**
     * 本番では DB::prohibitDestructiveCommands で巻き戻しのコマンドが止まるので、ここは手元とテストでしか動かない。
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
