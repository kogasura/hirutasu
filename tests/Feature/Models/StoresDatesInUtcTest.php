<?php

declare(strict_types=1);

use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('JST の時刻を渡しても、列には UTC で書き、読むと同じ時刻に戻る', function (Closure $factory, string $table, string $column): void {
    // JST の 2026-12-10 00:00:00.123456 は UTC の 2026-12-09 15:00:00.123456
    $jst = CarbonImmutable::parse('2026-12-10 00:00:00.123456', 'Asia/Tokyo');

    /** @var Factory<Seller|Site|SiteQr> $made */
    $made = $factory();
    $model = $made->create([$column => $jst]);

    expect(DB::table($table)->where('id', $model->getKey())->value($column))->toBe('2026-12-09 15:00:00.123456');

    $read = $model::query()->findOrFail($model->getKey())->getAttribute($column);
    expect($read)->toBeInstanceOf(CarbonImmutable::class)
        ->and($read->equalTo($jst))->toBeTrue();
})->with([
    'sellers.valid_from' => [fn () => Seller::factory(), 'sellers', 'valid_from'],
    'sites.stopped_at' => [fn () => Site::factory(), 'sites', 'stopped_at'],
    'site_qrs.issued_at' => [fn () => SiteQr::factory(), 'site_qrs', 'issued_at'],
]);

it('JST の時刻で足した版は、その時刻から current になる', function (): void {
    $first = Seller::factory()->create(['valid_from' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC')]);
    $second = Seller::factory()->create(['valid_from' => CarbonImmutable::parse('2026-12-10 00:00:00', 'Asia/Tokyo')]);

    expect(Seller::current(CarbonImmutable::parse('2026-12-09 23:59:59.999999', 'Asia/Tokyo'))?->id)->toBe($first->id)
        ->and(Seller::current(CarbonImmutable::parse('2026-12-10 00:00:00', 'Asia/Tokyo'))?->id)->toBe($second->id);
});

it('NULL はそのまま NULL で書く', function (): void {
    $site = Site::factory()->create(['stopped_at' => null]);

    expect(DB::table('sites')->where('id', $site->id)->value('stopped_at'))->toBeNull();
});
