<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use Carbon\CarbonImmutable;
use Database\Seeders\SampleOrdersSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| 手元の見本の注文（database/seeders/SampleOrdersSeeder.php）。手元の画面で「今日」と「明日」に数が出るか、やり直しで増えないか、手元の外で書かないか。
| 今は JST の 2026-12-03（木）10:00（UTC 01:00）。今日（12/3）の締切（12/2 12:00）は過ぎ、明日（12/4）は締切（12/3 12:00）の前。
*/

/**
 * 見本の店・品目・現場・注文の行の数（表 => 行の数）。
 *
 * @return array<string, int>
 */
function sampleSeederCounts(): array
{
    $counts = [];

    foreach (['kitchens', 'kitchen_accounts', 'menu_items', 'sites', 'site_qrs', 'sellers', 'service_days', 'orders', 'order_lines'] as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

/**
 * 見本を手元（APP_ENV=local）として流し、テストの環境に戻す。
 */
function sampleSeederRunAsLocal(): void
{
    app()['env'] = 'local';

    try {
        test()->seed(SampleOrdersSeeder::class);
    } finally {
        app()['env'] = 'testing';
    }
}

/**
 * 品目ごとの行の [品名, 数, 上限の字（無ければ null）] の一覧（上から）。
 *
 * @return list<array{0: string, 1: string, 2: string|null}>
 */
function sampleSeederLines(HTMLDocument $dom, string $list): array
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

function sampleSeederDom(string $path): HTMLDocument
{
    return HTMLDocument::createFromString((string) test()->get($path)->assertOk()->getContent(), LIBXML_NOERROR);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 01:00:00', 'UTC'));
});

it('手元で流すと、見本の店の今日と明日に PAID の数が品目ごとに出て、2 回流しても行が増えない', function (): void {
    sampleSeederRunAsLocal();
    $first = sampleSeederCounts();
    sampleSeederRunAsLocal();

    expect(sampleSeederCounts())->toBe($first)
        ->and($first['kitchens'])->toBe(1)
        ->and($first['orders'])->toBe(18)
        // 支払い済みの見本（取り消した物も）は確定済み。ほかは確定の状態を持たない
        ->and(DB::table('orders')->whereNotNull('paid_at')->where('status', 'CANCELED')->where('capture_status', 'CAPTURED')->exists())->toBeTrue()
        ->and(DB::table('orders')->whereRaw("NOT (captured_at <=> paid_at AND capture_status <=> IF(paid_at IS NULL, NULL, 'CAPTURED'))")->count())->toBe(0);

    $this->actingAs(KitchenAccount::query()->where('email', 'sample-shop@example.test')->firstOrFail(), 'kitchen');

    // 今日は締切の後なので確定の数。CANCELED・EXPIRED は数えない
    $today = sampleSeederDom('/kitchen');

    expect(trim((string) $today->querySelector('[data-today-paid]')?->textContent))->toBe('24食')
        ->and(sampleSeederLines($today, '[data-today-items]'))->toBe([
            ['唐揚げ弁当', '10食', null],
            ['焼き鮭弁当', '4食', null],
            ['のり弁当', '4食', null],
            ['生姜焼き弁当', '6食', null],
        ]);

    // 明日は受付中。期限の中の PENDING（生姜焼き 2）は数に入れず、残りにだけ効く
    $tomorrow = sampleSeederDom('/kitchen/tomorrow');

    expect(trim((string) $tomorrow->querySelector('[data-next-total]')?->textContent))->toBe('22食')
        ->and(trim((string) $tomorrow->querySelector('[data-next-state]')?->textContent))->toBe('受付中')
        ->and(sampleSeederLines($tomorrow, '[data-items]'))->toBe([
            ['唐揚げ弁当', '6食', '上限なし'],
            ['焼き鮭弁当', '4食', '上限なし'],
            ['のり弁当', '5食', '上限 5 食・売り切れ'],
            ['生姜焼き弁当', '7食', '上限 12 食・残り 3 食'],
            ['カツ丼', '0食', '上限なし'],
        ]);
});

it('手元（local）でない環境では、断って何も書かない', function (): void {
    expect(fn () => (new SampleOrdersSeeder)->run())->toThrow(RuntimeException::class, '見本の注文は手元（APP_ENV=local）でだけ入れます。')
        ->and(array_sum(sampleSeederCounts()))->toBe(0);
});
