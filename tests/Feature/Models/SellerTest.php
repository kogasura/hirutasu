<?php

declare(strict_types=1);

use App\Models\Seller;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * 版を 1 つ足す（valid_from は UTC の文字列）。
 */
function addSellerVersion(string $validFrom, string $tradeName = 'ひるたす'): Seller
{
    return Seller::factory()->create([
        'trade_name' => $tradeName,
        'valid_from' => CarbonImmutable::parse($validFrom, 'UTC'),
    ]);
}

it('モデルの書き換えは LogicException で、行は変わらない', function (): void {
    $seller = addSellerVersion('2026-12-01 00:00:00');

    $seller->forceFill(['trade_name' => '別の屋号']);

    expect(fn () => $seller->save())->toThrow(LogicException::class, '書き換えられません');
    expect(DB::table('sellers')->where('id', $seller->id)->value('trade_name'))->toBe('ひるたす');
});

it('モデルの消しは LogicException で、行は残る', function (string $method): void {
    $seller = addSellerVersion('2026-12-01 00:00:00');

    expect(fn () => $seller->{$method}())->toThrow(LogicException::class, '消せません');
    expect(DB::table('sellers')->where('id', $seller->id)->exists())->toBeTrue();
})->with(['delete']);

it('クエリビルダーの一括の書き換えと消しは LogicException で、行は変わらない', function (Closure $call): void {
    $seller = addSellerVersion('2026-12-01 00:00:00');
    $id = $seller->id;
    $before = (array) DB::table('sellers')->where('id', $id)->first();

    expect(fn () => $call($seller))->toThrow(LogicException::class);

    expect((array) DB::table('sellers')->where('id', $id)->first())->toBe($before);
})->with([
    'update' => [fn (Seller $seller) => Seller::query()->where('id', $seller->id)->update(['trade_name' => '別の屋号'])],
    'delete' => [fn (Seller $seller) => Seller::query()->where('id', $seller->id)->delete()],
]);

it('current は、その時刻までに始まった版のうち、いちばん新しい版を返す（未来の版は返さない）', function (): void {
    addSellerVersion('2026-12-01 00:00:00', '最初の版');
    $second = addSellerVersion('2026-12-10 00:00:00', '2 つ目の版');
    $future = addSellerVersion('2027-01-01 00:00:00', '先の版');

    expect(Seller::current(CarbonImmutable::parse('2026-12-20 00:00:00', 'UTC'))?->id)->toBe($second->id);
    expect(Seller::current(CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC'))?->id)->toBe($future->id);
});
