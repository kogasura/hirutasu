<?php

declare(strict_types=1);

use App\Domain\Seller\AddressMode;
use App\Models\Seller;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * 版を 1 つ足す（valid_from は UTC の文字列）。
 */
function addSellerVersion(string $validFrom, string $tradeName = '昼タス'): Seller
{
    return Seller::factory()->create([
        'trade_name' => $tradeName,
        'valid_from' => CarbonImmutable::parse($validFrom, 'UTC'),
    ]);
}

it('版を足せて、created_at は入り、updated_at の列は書かない', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 01:02:03.456789', 'UTC'));

    $seller = Seller::factory()->create(['address_mode' => AddressMode::Shown]);

    $row = (array) DB::table('sellers')->where('id', $seller->id)->first();
    expect($row['address_mode'])->toBe('SHOWN')
        ->and($row['created_at'])->toBe('2026-12-03 01:02:03.456789')
        ->and($row['valid_from'])->toBe('2026-12-03 01:02:03.456789')
        ->and($row)->not->toHaveKey('updated_at');

    expect(Seller::query()->findOrFail($seller->id)->address_mode)->toBe(AddressMode::Shown);
});

it('モデルの書き換えは LogicException で、行は変わらない', function (): void {
    $seller = addSellerVersion('2026-12-01 00:00:00');

    $seller->forceFill(['trade_name' => '別の屋号']);

    expect(fn () => $seller->save())->toThrow(LogicException::class, '書き換えられません');
    expect(DB::table('sellers')->where('id', $seller->id)->value('trade_name'))->toBe('昼タス');
});

it('モデルの書き換えは、event を通さない saveQuietly でも LogicException', function (): void {
    $seller = addSellerVersion('2026-12-01 00:00:00');

    $seller->forceFill(['trade_name' => '別の屋号']);

    expect(fn () => $seller->saveQuietly())->toThrow(LogicException::class, '書き換えられません');
    expect(DB::table('sellers')->where('id', $seller->id)->value('trade_name'))->toBe('昼タス');
});

it('モデルの消しは LogicException で、行は残る', function (string $method): void {
    $seller = addSellerVersion('2026-12-01 00:00:00');

    expect(fn () => $seller->{$method}())->toThrow(LogicException::class, '消せません');
    expect(DB::table('sellers')->where('id', $seller->id)->exists())->toBeTrue();
})->with(['delete', 'deleteQuietly', 'forceDelete']);

it('クエリビルダーの一括の書き換えと消しは LogicException で、行は変わらない', function (Closure $call): void {
    $seller = addSellerVersion('2026-12-01 00:00:00');
    // モデルの increment は投げる前にモデルの値を変えるので、id を先に控える
    $id = $seller->id;
    $before = (array) DB::table('sellers')->where('id', $id)->first();

    expect(fn () => $call($seller))->toThrow(LogicException::class);

    expect((array) DB::table('sellers')->where('id', $id)->first())->toBe($before);
})->with([
    'update' => [fn (Seller $seller) => Seller::query()->where('id', $seller->id)->update(['trade_name' => '別の屋号'])],
    'upsert' => [fn (Seller $seller) => Seller::query()->upsert([['id' => $seller->id, 'trade_name' => '別の屋号']], ['id'], ['trade_name'])],
    'delete' => [fn (Seller $seller) => Seller::query()->where('id', $seller->id)->delete()],
    'forceDelete' => [fn (Seller $seller) => Seller::query()->where('id', $seller->id)->forceDelete()],
    'increment' => [fn (Seller $seller) => Seller::query()->where('id', $seller->id)->increment('id')],
    'decrement' => [fn (Seller $seller) => Seller::query()->where('id', $seller->id)->decrement('id')],
    'incrementEach' => [fn (Seller $seller) => Seller::query()->where('id', $seller->id)->incrementEach(['id' => 1])],
    'decrementEach' => [fn (Seller $seller) => Seller::query()->where('id', $seller->id)->decrementEach(['id' => 1])],
    'touch' => [fn (Seller $seller) => Seller::query()->where('id', $seller->id)->touch('valid_from')],
    'updateOrInsert' => [fn (Seller $seller) => Seller::query()->updateOrInsert(['id' => $seller->id], ['trade_name' => '別の屋号'])],
    'truncate' => [fn (Seller $seller) => Seller::query()->truncate()],
    'モデルの increment' => [fn (Seller $seller) => $seller->increment('id')],
]);

it('current は、その時刻までに始まった版のうち、いちばん新しい版を返す（未来の版は返さない）', function (): void {
    addSellerVersion('2026-12-01 00:00:00', '最初の版');
    $second = addSellerVersion('2026-12-10 00:00:00', '2 つ目の版');
    $future = addSellerVersion('2027-01-01 00:00:00', '先の版');

    expect(Seller::current(CarbonImmutable::parse('2026-12-20 00:00:00', 'UTC'))?->id)->toBe($second->id);
    expect(Seller::current(CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC'))?->id)->toBe($future->id);
});

it('current は、始まる時刻ちょうどの版を返し、1 マイクロ秒前には返さない', function (): void {
    $first = addSellerVersion('2026-12-01 00:00:00', '最初の版');
    $second = addSellerVersion('2026-12-10 00:00:00.000001', '2 つ目の版');

    expect(Seller::current(CarbonImmutable::parse('2026-12-10 00:00:00.000000', 'UTC'))?->id)->toBe($first->id)
        ->and(Seller::current(CarbonImmutable::parse('2026-12-10 00:00:00.000001', 'UTC'))?->id)->toBe($second->id);
});

it('current は、始まった版が無ければ null', function (): void {
    expect(Seller::current(CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC')))->toBeNull();

    addSellerVersion('2026-12-10 00:00:00');

    expect(Seller::current(CarbonImmutable::parse('2026-12-09 23:59:59.999999', 'UTC')))->toBeNull();
});

it('current は、同じ時刻に始まる版が 2 つなら、後から足した版を返す', function (): void {
    addSellerVersion('2026-12-01 00:00:00', '先に足した版');
    $later = addSellerVersion('2026-12-01 00:00:00', '後から足した版');

    expect(Seller::current(CarbonImmutable::parse('2026-12-02 00:00:00', 'UTC'))?->id)->toBe($later->id);
});

it('current は、JST の時刻を渡しても UTC に直して比べる', function (): void {
    // UTC の 2026-12-10 00:00 は JST の 2026-12-10 09:00
    $first = addSellerVersion('2026-12-01 00:00:00', '最初の版');
    $second = addSellerVersion('2026-12-10 00:00:00', '2 つ目の版');

    expect(Seller::current(new DateTimeImmutable('2026-12-10 08:59:59', new DateTimeZone('Asia/Tokyo')))?->id)->toBe($first->id)
        ->and(Seller::current(new DateTimeImmutable('2026-12-10 09:00:00', new DateTimeZone('Asia/Tokyo')))?->id)->toBe($second->id);
});
