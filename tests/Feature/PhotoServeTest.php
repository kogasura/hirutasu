<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Support\StateWrites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| 品目の写真の配信（設計書 §9-9・P-12）を、公開の組の HTTP で確かめる。ログインしない。
| 写真の行とファイルは HTTP を通さずに置く（local の disk を偽物にする・storage/app/private/menu/<publicKey>.jpg）。
| 止めた店の写真と、推した publicKey は、どれも同じ 404（理由を出し分けない）。
*/

const PHOTO_SERVE_JPEG = "\xFF\xD8\xFF\xE0配る写真の中身\xFF\xD9";

/**
 * 店の品目に写真の行とファイルを置く。
 *
 * @param  array<string, mixed>  $kitchen
 */
function photoServeSeed(array $kitchen = []): MenuItemImage
{
    $owner = Kitchen::factory()->create($kitchen);
    $item = MenuItem::factory()->create(['kitchen_id' => $owner->id]);
    $image = MenuItemImage::factory()->forItem($item)->create(['byte_size' => strlen(PHOTO_SERVE_JPEG)]);
    Storage::disk('local')->put('menu/'.$image->public_key.'.jpg', PHOTO_SERVE_JPEG);

    return $image;
}

function photoServeGet(string $publicKey): TestResponse
{
    return test()->get('/p/'.$publicKey.'.jpg');
}

function photoServeGetSmall(string $publicKey): TestResponse
{
    return test()->get('/p/s/'.$publicKey.'.jpg');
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

it('一覧に出す小さい写真は、正方形に縮めた JPEG を長く残す形で返し、2 回目は置いた物を返す', function (): void {
    $image = photoServeSeed();
    Storage::disk('local')->put(photoTestPath($image->public_key), photoTestJpeg(1200, 800));

    $response = photoServeGetSmall($image->public_key)->assertStatus(200)->assertHeader('Content-Type', 'image/jpeg');
    $small = (string) $response->getContent();
    $size = getimagesizefromstring($small);

    expect([$size[0] ?? null, $size[1] ?? null, $size[2] ?? null])->toBe([216, 216, IMAGETYPE_JPEG])
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=31536000')->toContain('immutable')
        ->and($response->headers->getCookies())->toBe([])
        // 置いた小さい写真と、もとの写真だけ（一時のファイルは残らない）
        ->and(photoTestFiles())->toEqualCanonicalizing([photoTestPath($image->public_key), 'menu/small/'.$image->public_key.'.jpg']);

    Storage::disk('local')->put('menu/small/'.$image->public_key.'.jpg', '置いてある小さい写真');
    expect(photoServeGetSmall($image->public_key)->getContent())->toBe('置いてある小さい写真');
});

it('小さい写真の置き場を作れなくても、小さい写真を返す', function (): void {
    $image = photoServeSeed();
    Storage::disk('local')->put(photoTestPath($image->public_key), photoTestJpeg());
    // フォルダの名前にファイルを置いて、mkdir を失敗させる
    Storage::disk('local')->put('menu/small', 'x');

    $small = (string) photoServeGetSmall($image->public_key)->assertStatus(200)->getContent();

    expect(getimagesizefromstring($small)[0] ?? null)->toBe(216);
});

it('小さい写真を作れないときは、もとの写真を返す', function (): void {
    $image = photoServeSeed();

    expect(photoServeGetSmall($image->public_key)->assertStatus(200)->getContent())->toBe(PHOTO_SERVE_JPEG);
});

it('止めた店と止めた写真は、小さい写真も 404', function (Closure $break): void {
    $image = photoServeSeed(['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto, 'published_at' => now()]);
    $break($image);

    photoServeAssertNotFound(photoServeGet($image->public_key));
    photoServeAssertNotFound(photoServeGetSmall($image->public_key));
})->with([
    '運営が止めた写真' => [fn (MenuItemImage $image) => $image->forceFill(['disabled_at' => now()])->save()],
    '止めた店' => [fn (MenuItemImage $image) => StateWrites::run(fn () => Kitchen::query()->findOrFail($image->kitchen_id)
        ->forceFill(['status' => KitchenStatus::Suspended, 'suspended_at' => now()])->save())],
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
]);
