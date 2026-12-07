<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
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
| 弁当を足すときの写真（設計書 §6-2 K-5・K-7・ユーザーの決定 2026-12-07）を、オーナーの組の HTTP で確かめる。
| 写真は無くてよい。送るときは品名・値段と一緒に検査し、品目と写真を 1 つのトランザクションで書く（どちらかだけを残さない）。
| 店 A のオーナーでログインする。ファイルは local の disk を偽物にして見る（写真の道具は tests/Pest.php）。
*/

/**
 * 弁当を足す画面から送る。
 *
 * @param  array<string, mixed>  $input
 */
function createPhotoPost(array $input): TestResponse
{
    return test()->from(route('kitchen.menu.create'))->post(route('kitchen.menu.store'), $input + ['name' => '唐揚げ弁当', 'unit_price' => '650']);
}

/**
 * 品目を scope を外して引く。
 *
 * @return list<MenuItem>
 */
function createPhotoItems(): array
{
    return array_values(MenuItem::query()->withoutGlobalScope(KitchenScope::class)->withTrashed()->get()->all());
}

beforeEach(function (): void {
    Storage::fake('local');
    $this->kitchen = Kitchen::factory()->create(['name' => 'おんたけ弁当']);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->otherKitchen = Kitchen::factory()->create();
    $this->actingAs($this->owner, 'kitchen');
});

describe('写真と一緒に足す', function (): void {
    it('品目と写真（行・ファイル）を作り、監査を「足した」と「写真を入れた」の 2 行書いて一覧へ戻す', function (): void {
        createPhotoPost(['photo' => photoTestUpload(photoTestJpeg(1600, 800))])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kitchen.menu'));

        $item = MenuItem::query()->withoutGlobalScope(KitchenScope::class)->sole();
        $image = photoTestImages()->sole();
        $stored = (string) Storage::disk('local')->get(photoTestPath($image->public_key));
        $size = getimagesizefromstring($stored);

        expect($item->kitchen_id)->toBe($this->kitchen->id)
            ->and($item->name)->toBe('唐揚げ弁当')
            ->and($image->menu_item_id)->toBe($item->id)
            ->and($image->kitchen_id)->toBe($this->kitchen->id)
            ->and($image->content_type)->toBe('image/jpeg')
            ->and($image->byte_size)->toBe(strlen($stored))
            ->and($image->disabled_at)->toBeNull()
            // サーバーで作り直す（長い辺 1200px・JPEG）。一時のファイルは残らない
            ->and([$size[0] ?? null, $size[1] ?? null, $size[2] ?? null])->toBe([1200, 600, IMAGETYPE_JPEG])
            ->and(photoTestFiles())->toBe([photoTestPath($image->public_key)]);

        $logs = AuditLog::query()->orderBy('id')->get();
        expect($logs->pluck('action')->all())->toBe(['menu_item.created', 'menu_item.photo_set'])
            ->and($logs->pluck('actor_type')->unique()->all())->toBe([ActorType::KitchenOwner])
            ->and($logs->pluck('actor_id')->unique()->all())->toBe([$this->owner->id])
            ->and($logs->pluck('target_id')->unique()->all())->toBe([(string) $item->id])
            ->and($logs[1]?->metadata)->toBe(['detail' => ['byteSize' => $image->byte_size, 'replaced' => false]]);

        // 弁当を直す画面に、入れた写真が出る
        $this->get(route('kitchen.menu.edit', ['menuItem' => $item->id]))->assertSee(route('public.photo', ['token' => $image->public_key]), false);
    });

    it('写真を選ばない（欄が空）ときは、品目だけを作る', function (array $photo): void {
        createPhotoPost($photo)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kitchen.menu'));

        expect(createPhotoItems())->toHaveCount(1)
            ->and(photoTestImages()->count())->toBe(0)
            ->and(photoTestFiles())->toBe([])
            ->and(AuditLog::query()->sole()->action)->toBe('menu_item.created');
    })->with([
        '送らない' => [[]],
    ]);

    it('送られた店の id は使わず、品目も写真も文脈の店に作る', function (): void {
        createPhotoPost(['kitchen_id' => (string) $this->otherKitchen->id, 'photo' => photoTestUpload(photoTestJpeg())])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kitchen.menu'));

        expect(createPhotoItems()[0]->kitchen_id ?? null)->toBe($this->kitchen->id)
            ->and(photoTestImages()->sole()->kitchen_id)->toBe($this->kitchen->id)
            ->and(photoTestImages()->where('kitchen_id', $this->otherKitchen->id)->exists())->toBeFalse();
    });
});

describe('断る（品目も写真も書かない）', function (): void {
    it(':dataset の写真は、品名と値段が正しくても断り、何も書かない', function (Closure $photo, string $message): void {
        createPhotoPost(['photo' => $photo()])
            ->assertRedirect(route('kitchen.menu.create'))
            ->assertSessionHasErrors(['photo' => $message]);

        expect(createPhotoItems())->toBe([]);
        photoTestAssertNothingStored();
    })->with([
        'JPEG でない物' => [fn () => photoTestUpload('これは写真ではありません'), '写真は JPEG にしてください'],
        '1MB を越える' => [fn () => photoTestUpload(photoTestJpeg().str_repeat("\0", 1048577)), '写真は 1MB までにしてください'],
    ]);

    it('枠（image_quota）がいっぱいなら、品目も戻し、書いた写真のファイルも消す', function (): void {
        StateWrites::run(fn () => $this->kitchen->forceFill(['image_quota' => 1])->save());
        $full = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => '焼き鮭弁当']);
        $existing = MenuItemImage::factory()->forItem($full)->create();
        Storage::disk('local')->put(photoTestPath($existing->public_key), photoTestJpeg());

        createPhotoPost(['photo' => photoTestUpload(photoTestJpeg())])
            ->assertRedirect(route('kitchen.menu.create'))
            ->assertSessionHasErrors(['photo' => '写真は店ごとに 1 枚までです']);

        expect(array_map(fn (MenuItem $item): int => $item->id, createPhotoItems()))->toBe([$full->id])
            ->and(photoTestImages()->sole()->id)->toBe($existing->id)
            ->and(photoTestFiles())->toBe([photoTestPath($existing->public_key)])
            ->and(AuditLog::query()->count())->toBe(0);
    });
});
