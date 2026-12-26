<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Seller;
use App\Models\Site;
use Carbon\CarbonImmutable;
use Database\Seeders\KitchenShowcaseOrdersSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| 本番の見せる店（三村商店・id 2）の見本の注文（database/seeders/KitchenShowcaseOrdersSeeder.php）。
| 流すのは JST の 2026-12-08（火）10:00（UTC 01:00）。店は月〜土に営業し、締切は前日 12:00。見本は 12/8・12/9・12/10 の 3 日分で、翌日に流すと 12/11 の分が増える。
| 画面は翌日（12/9 10:00）に開く。今日（12/9）は締切の後、明日（12/10）は受付中。
| 品目は並び順に 5 つ（1 番目は上限 5）と、休み中の 1 つ。見本の 1 日分は 7・5・4・3・2 食で、1 番目は上限の半分の 2 食に切り詰める。
*/

/**
 * 見本が書く表の行の数（表 => 行の数）。
 *
 * @return array<string, int>
 */
function showcaseCounts(): array
{
    $counts = [];

    foreach (['sites', 'site_qrs', 'service_days', 'orders', 'order_lines'] as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

/**
 * 品目ごとの行の [品名, 数, 上限の字（無ければ null）] の一覧（上から）。
 *
 * @return list<array{0: string, 1: string, 2: string|null}>
 */
function showcaseLines(HTMLDocument $dom, string $list): array
{
    $lines = [];

    foreach ($dom->querySelectorAll($list.' [data-item-row]') as $li) {
        $limit = $li->querySelector('[data-item-limit]');
        $lines[] = [
            trim((string) $li->querySelector('.name')?->textContent),
            trim((string) $li->querySelector('.count')?->textContent),
            $limit === null ? null : trim($limit->textContent),
        ];
    }

    return $lines;
}

function showcaseDom(string $path): HTMLDocument
{
    return HTMLDocument::createFromString((string) test()->get($path)->assertOk()->getContent(), LIBXML_NOERROR);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-08 01:00:00', 'UTC'));
    Seller::factory()->create(['valid_from' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC')]);
    $this->kitchen = Kitchen::factory()->create([
        'id' => 2,
        'name' => '三村商店',
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'),
        'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5, 6])->toBits(),
    ]);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => 2]);
    MenuItem::factory()->create(['kitchen_id' => 2, 'name' => '休みの弁当', 'unit_price' => 500, 'sort_order' => 0, 'is_resting' => true]);

    foreach (['カツ丼', '日替わり弁当', '生姜焼丼', '揚げ物弁当', 'カツ弁当'] as $i => $name) {
        MenuItem::factory()->create(['kitchen_id' => 2, 'name' => $name, 'unit_price' => 500, 'sort_order' => $i + 1, 'daily_limit' => $i === 0 ? 5 : null]);
    }
});

it('流すと 3 日分の PAID の見本が入り、同じ日に流し直しても増えず、翌日に流すと新しい日の分だけ増える', function (): void {
    $this->seed(KitchenShowcaseOrdersSeeder::class);
    $first = showcaseCounts();
    $this->seed(KitchenShowcaseOrdersSeeder::class);

    expect(showcaseCounts())->toBe($first)
        ->and($first)->toBe(['sites' => 3, 'site_qrs' => 3, 'service_days' => 3, 'orders' => 21, 'order_lines' => 33])
        ->and(DB::table('service_days')->orderBy('service_date')->pluck('service_date')->all())->toBe(['2026-12-08', '2026-12-09', '2026-12-10']);

    // 現場は止め、QR はトークンを持たない（お客さんが開けない）。注文は試験の印で、Stripe の ID と完了画面のトークンを持たない
    expect(DB::table('sites')->whereNull('stopped_at')->count())->toBe(0)
        ->and(DB::table('site_qrs')->whereNotNull('token_hash')->count())->toBe(0)
        ->and(DB::table('orders')->where('status', 'PAID')->where('livemode', false)->where('stripe_account_id', 'acct_hirutasu_sample')
            ->whereNull('payment_intent_id')->whereNull('checkout_session_id')->whereNull('access_token_hash')
            ->where('capture_status', 'CAPTURED')->whereColumn('captured_at', 'paid_at')->count())->toBe(21)
        ->and(DB::table('orders')->distinct()->count('site_id'))->toBe(3)
        ->and(DB::table('orders')->join('service_days', 'service_days.id', '=', 'orders.service_day_id')->whereColumn('orders.paid_at', '>=', 'service_days.cutoff_at')->count())->toBe(0)
        ->and(DB::table('orders')->where('service_day_id', DB::table('service_days')->where('service_date', '2026-12-09')->value('id'))->orderBy('receipt_no')->pluck('receipt_no')->all())->toBe([1, 2, 3, 4, 5, 6, 7]);

    // 翌日に流すと、新しい「その次のお弁当の日」（12/11）の 1 日分だけ増える
    $this->travelTo(CarbonImmutable::parse('2026-12-09 01:00:00', 'UTC'));
    $this->seed(KitchenShowcaseOrdersSeeder::class);

    expect(showcaseCounts())->toBe(['sites' => 3, 'site_qrs' => 3, 'service_days' => 4, 'orders' => 28, 'order_lines' => 44])
        ->and(DB::table('service_days')->max('service_date'))->toBe('2026-12-11');

    $this->actingAs($this->owner, 'kitchen');

    $today = showcaseDom('/kitchen');

    expect(trim((string) $today->querySelector('[data-today-paid]')?->textContent))->toBe('16食')
        ->and(showcaseLines($today, '[data-today-items]'))->toBe([
            ['カツ丼', '2食', null],
            ['日替わり弁当', '5食', null],
            ['生姜焼丼', '4食', null],
            ['揚げ物弁当', '3食', null],
            ['カツ弁当', '2食', null],
        ]);

    $tomorrow = showcaseDom('/kitchen/tomorrow');

    expect(trim((string) $tomorrow->querySelector('[data-next-total]')?->textContent))->toBe('16食')
        ->and(trim((string) $tomorrow->querySelector('[data-next-state]')?->textContent))->toBe('受付中')
        ->and(showcaseLines($tomorrow, '[data-items]'))->toBe([
            ['休みの弁当', '0食', '上限なし'],
            ['カツ丼', '2食', '上限 5 食・残り 3 食'],
            ['日替わり弁当', '5食', '上限なし'],
            ['生姜焼丼', '4食', '上限なし'],
            ['揚げ物弁当', '3食', '上限なし'],
            ['カツ弁当', '2食', '上限なし'],
        ]);
});

it('本物の注文がもうある日には足さず、ほかの日にだけ足す', function (): void {
    $this->seed(KitchenShowcaseOrdersSeeder::class);
    // 12/9 の 1 件だけを本物の注文にし、見本の注文を全部消した形にする
    $dayId = DB::table('service_days')->where('service_date', '2026-12-09')->value('id');
    $realId = DB::table('orders')->where('service_day_id', $dayId)->min('id');
    DB::table('order_lines')->where('order_id', '<>', $realId)->delete();
    DB::table('orders')->where('id', '<>', $realId)->delete();
    DB::table('orders')->where('id', $realId)->update(['stripe_account_id' => 'acct_1Real']);

    $this->seed(KitchenShowcaseOrdersSeeder::class);

    expect(DB::table('orders')->where('service_day_id', $dayId)->pluck('id')->all())->toBe([$realId])
        ->and(DB::table('orders')->where('stripe_account_id', 'acct_hirutasu_sample')->count())->toBe(14);
});

it(':dataset と、断って何も書かない', function (Closure $breaks, string $message): void {
    $breaks($this->kitchen);
    $before = showcaseCounts();

    expect(fn () => (new KitchenShowcaseOrdersSeeder)->run())->toThrow(RuntimeException::class, $message)
        ->and(showcaseCounts())->toBe($before);
})->with([
    '店の名前が合わない' => [fn (Kitchen $kitchen) => $kitchen->forceFill(['name' => '別の店'])->save(), '店 2（三村商店）が見つかりません。'],
    '売り手の版が無い' => [fn () => DB::table('sellers')->delete(), '売り手の版がありません。'],
    '同じ名前の現場が止まっていない' => [fn () => Site::factory()->create(['name' => '見本の現場 B（試験）', 'stopped_at' => null]), '現場「見本の現場 B（試験）」が止まっていません。'],
]);
