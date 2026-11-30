<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Models\Scopes\KitchenScope;
use App\Support\StateWrites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| 品目の写真の配信（設計書 §9-9・P-12）を、公開の組の HTTP で確かめる。ログインしない。
| 写真の行とファイルは HTTP を通さずに置く（local の disk を偽物にする・storage/app/private/menu/<publicKey>.jpg）。
| 無い・止めた写真・消した品目・止めた店・消した店は、どれも同じ 404（理由を出し分けない）。
*/

const PHOTO_SERVE_JPEG = "\xFF\xD8\xFF\xE0配る写真の中身\xFF\xD9";

/**
 * 店の品目に写真の行とファイルを置く。
 *
 * @param  array<string, mixed>  $kitchen
 */
function photoServeSeed(array $kitchen = [], string $jpeg = PHOTO_SERVE_JPEG): MenuItemImage
{
    $owner = Kitchen::factory()->create($kitchen);
    $item = MenuItem::factory()->create(['kitchen_id' => $owner->id]);
    $image = MenuItemImage::factory()->forItem($item)->create(['byte_size' => strlen($jpeg)]);
    Storage::disk('local')->put('menu/'.$image->public_key.'.jpg', $jpeg);

    return $image;
}

function photoServeGet(string $publicKey): TestResponse
{
    return test()->get('/p/'.$publicKey.'.jpg');
}

/**
 * どの 404 も同じ形（中身も見分けられない）。
 */
function photoServeAssertNotFound(TestResponse $response): void
{
    $response->assertStatus(404)->assertHeader('Cache-Control', 'no-store, private');
    expect($response->headers->getCookies())->toBe([])
        ->and((string) $response->getContent())->not->toContain('配る写真の中身');
}

beforeEach(function (): void {
    Storage::fake('local');
});

it('publicKey で写真を返す。JPEG・短めの public のキャッシュ・nosniff で、クッキーを付けない', function (): void {
    $image = photoServeSeed(['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto, 'published_at' => now()]);

    $response = photoServeGet($image->public_key)->assertStatus(200)
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->getContent())->toBe(PHOTO_SERVE_JPEG)
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')
        ->and($response->headers->get('Content-Length'))->toBe((string) strlen(PHOTO_SERVE_JPEG))
        ->and($response->headers->getCookies())->toBe([]);
});

it('始める前の店（DRAFT）でも、ほかの店のオーナーが開いても返す', function (): void {
    $image = photoServeSeed(['status' => KitchenStatus::Draft]);
    $other = Kitchen::factory()->create();
    $this->actingAs(KitchenAccount::factory()->create(['kitchen_id' => $other->id]), 'kitchen');

    // ほかの店のオーナーが開いても同じ写真が返る（配信は publicKey だけで引く）
    photoServeGet($image->public_key)->assertStatus(200);
});

it('止めた写真・消した品目・止めた店・差し戻しの店・消した店・ファイルの無い写真は 404', function (Closure $break): void {
    $image = photoServeSeed(['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto, 'published_at' => now()]);
    $break($image);

    photoServeAssertNotFound(photoServeGet($image->public_key));
})->with([
    '止めた写真' => [fn (MenuItemImage $image) => $image->forceFill(['disabled_at' => now()])->save()],
    '消した品目' => [fn (MenuItemImage $image) => MenuItem::query()->withoutGlobalScope(KitchenScope::class)->findOrFail($image->menu_item_id)->delete()],
    '止めた店' => [fn (MenuItemImage $image) => StateWrites::run(fn () => Kitchen::query()->findOrFail($image->kitchen_id)
        ->forceFill(['status' => KitchenStatus::Suspended, 'suspended_at' => now()])->save())],
    '差し戻しの店' => [fn (MenuItemImage $image) => StateWrites::run(fn () => Kitchen::query()->findOrFail($image->kitchen_id)
        ->forceFill(['status' => KitchenStatus::Rejected, 'approved_via' => null, 'published_at' => null])->save())],
    '消した店' => [fn (MenuItemImage $image) => StateWrites::run(fn () => Kitchen::query()->findOrFail($image->kitchen_id)->delete())],
    'ファイルが無い' => [fn (MenuItemImage $image) => Storage::disk('local')->delete('menu/'.$image->public_key.'.jpg')],
]);

it('publicKey を推しても、別の写真に届かない', function (): void {
    $image = photoServeSeed();
    $key = $image->public_key;
    $last = $key[31];
    $flipped = $last === 'A' ? 'B' : 'A';

    // 1 字違い・大文字と小文字の違い（ascii_bin で比べる）・長さ違い・行の id
    photoServeAssertNotFound(photoServeGet(substr($key, 0, 31).$flipped));
    $swapped = strtolower($key) !== $key ? strtolower($key) : strtoupper($key);
    photoServeAssertNotFound(photoServeGet($swapped));
    photoServeAssertNotFound(photoServeGet(substr($key, 0, 31)));
    photoServeAssertNotFound(photoServeGet($key.'A'));
    photoServeAssertNotFound(photoServeGet((string) $image->id));

    // 本物は返る
    photoServeGet($key)->assertStatus(200);
});

it('ファイルの名前を辿る形（.. や / や .）は route に当たらない', function (string $path): void {
    photoServeSeed();

    $this->get($path)->assertStatus(404);
})->with([
    '上へ' => ['/p/..%2F..%2F.env.jpg'],
    '一時のファイル' => ['/p/sample.jpg.tmp'],
    'jpg でない' => ['/p/sample.png'],
]);

it('写真が 2 枚あっても、publicKey ごとに自分の写真だけを返し、推した値で別の写真に届かない', function (): void {
    $published = ['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto, 'published_at' => now()];
    $first = photoServeSeed($published);
    $secondJpeg = "\xFF\xD8\xFF\xE0もう 1 枚の写真\xFF\xD9";
    $second = photoServeSeed($published, $secondJpeg);

    expect(photoServeGet($first->public_key)->assertStatus(200)->getContent())->toBe(PHOTO_SERVE_JPEG)
        ->and(photoServeGet($second->public_key)->assertStatus(200)->getContent())->toBe($secondJpeg);

    // 1 枚目の publicKey を少し変えた値・行の id では、2 枚目の中身も返らない
    $key = $first->public_key;
    $guesses = [
        substr($key, 0, 31).($key[31] === 'A' ? 'B' : 'A'),
        substr($second->public_key, 0, 31).($second->public_key[31] === 'A' ? 'B' : 'A'),
        (string) $second->id,
    ];

    foreach ($guesses as $guess) {
        $response = photoServeGet($guess);
        photoServeAssertNotFound($response);
        expect((string) $response->getContent())->not->toContain('もう 1 枚の写真');
    }
});
