<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 片付け（hirutasu:order-sweep）のテストの注文。Console の OrderSweepTest と OrderSweepRetryTest が使う。
 */
final class SweepOrders
{
    /**
     * 注文の行を DB に直に足す（店・現場・QR・売り手・お弁当の日も作る）。既定は期限を過ぎた PENDING（決済画面あり）。id を返す。
     *
     * @param  array<string, mixed>  $overrides  注文の列
     * @param  array<string, mixed>  $day  お弁当の日の列
     */
    public static function create(array $overrides = [], array $day = []): int
    {
        $kitchen = Kitchen::factory()->create();
        $site = Site::factory()->create();
        $seller = Seller::factory()->create();

        $dayId = DB::table('service_days')->insertGetId([
            'kitchen_id' => $kitchen->id,
            'service_date' => '2026-12-10',
            'cutoff_at' => '2026-12-09 03:00:00.000000',
            'created_at' => '2026-12-06 00:00:00.000000',
            'updated_at' => '2026-12-06 00:00:00.000000',
            ...$day,
        ]);

        SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);

        return DB::table('orders')->insertGetId([
            'service_day_id' => $dayId,
            'site_id' => $site->id,
            'kitchen_id' => $kitchen->id,
            'status' => 'PENDING',
            'hold_expires_at' => '2026-12-08 01:10:00.000000',
            'checkout_session_id' => 'cs_test_sweep_'.Str::random(12),
            'livemode' => false,
            'payment_intent_id' => null,
            'amount' => 1300,
            'site_name_snapshot' => $site->name,
            'site_prefecture_snapshot' => $site->prefecture,
            'site_address_snapshot' => $site->address,
            'seller_id' => $seller->id,
            'stripe_account_id' => 'acct_fake_for_tests',
            'access_token_hash' => hash('sha256', Str::random(16)),
            'notice_consent_version' => '2026-12-01',
            'created_at' => '2026-12-08 01:00:00.000000',
            'updated_at' => '2026-12-08 01:00:00.000000',
            ...$overrides,
        ]);
    }

    /**
     * 取り消して返金を頼み損ねた注文（拾い直しの対象）。最後の更新は 6 分前。
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function refundDue(array $overrides = []): int
    {
        return self::create([
            'status' => 'CANCELED',
            'refund_status' => 'PENDING',
            'refund_id' => null,
            'payment_intent_id' => 'pi_test_'.Str::random(12),
            'updated_at' => '2026-12-08 01:14:00.000000',
            ...$overrides,
        ]);
    }

    /**
     * 注文の列を、cast を通さずに読む。
     *
     * @return array<string, mixed>
     */
    public static function row(int $id): array
    {
        $row = DB::table('orders')->where('id', $id)->first();
        assert($row !== null);

        return (array) $row;
    }

    /**
     * 注文の監査の行の [action, actor_type, metadata]（古い順）。
     *
     * @return list<array{0: string, 1: ActorType, 2: array<string, mixed>}>
     */
    public static function audits(int $id): array
    {
        /** @var list<array{0: string, 1: ActorType, 2: array<string, mixed>}> */
        return array_values(AuditLog::query()->where('target_type', 'order')->where('target_id', (string) $id)->orderBy('id')->get()
            ->map(static fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->metadata])->all());
    }
}
