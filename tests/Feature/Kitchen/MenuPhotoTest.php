<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Support\StateWrites;
use Dom\HTMLDocument;
use Dom\Node;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| 品目の写真（設計書 §6-2 K-7・§9-9・Q-25）を、オーナーの組の HTTP で確かめる。
| 店 A のオーナーでログインする。ファイルは local の disk を偽物にして見る（storage/app/private/menu/<publicKey>.jpg）。
| テストの中は店の文脈が無いので、品目と写真は scope を外して引く（写真の道具は tests/Pest.php）。
| 口は弁当を直す画面のいちばん上の写真の枠と「ほかの操作」。前の写真の画面の URL は弁当を直す画面へ 301（ユーザーの決定 2026-12-07）。
*/

function photoTestItem(Kitchen $kitchen, string $name = '唐揚げ弁当'): MenuItem
{
    return MenuItem::factory()->create(['kitchen_id' => $kitchen->id, 'name' => $name]);
}

/**
 * SOI の直後に EXIF（APP1）を差し込んだ JPEG。中に撮影の位置に見立てた印を置く。
 */
function photoTestJpegWithExif(string $mark): string
{
    $jpeg = photoTestJpeg();
    $payload = "Exif\0\0MM\0*\0\0\0\x08".$mark;
    $segment = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

    return substr($jpeg, 0, 2).$segment.substr($jpeg, 2);
}

/**
 * 弁当を直す画面から送る。$photo が null なら写真を付けずに送る。
 */
function photoTestPost(MenuItem $item, mixed $photo): TestResponse
{
    return test()->from(photoTestEdit($item))
        ->post(route('kitchen.menu.photo.store', ['menuItem' => $item->id]), $photo === null ? [] : ['photo' => $photo]);
}

/**
 * 写真の行とファイルを置く（HTTP を通さずに前の状態を作る）。
 */
function photoTestSeed(MenuItem $item, ?string $jpeg = null): MenuItemImage
{
    $jpeg ??= photoTestJpeg();
    $image = MenuItemImage::factory()->forItem($item)->create(['byte_size' => strlen($jpeg)]);
    Storage::disk('local')->put(photoTestPath($image->public_key), $jpeg);

    return $image;
}

/**
 * 弁当を直す画面の URL（写真の操作の後に戻る所）。
 */
function photoTestEdit(MenuItem $item): string
{
    return route('kitchen.menu.edit', ['menuItem' => $item->id]);
}

function photoTestDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

/**
 * 送った後に戻る弁当を直す画面（テストの要求はクッキーを持ち越さないので、セッションの id を渡して知らせと断る文を読む）。
 */
function photoTestEditDom(MenuItem $item): HTMLDocument
{
    return photoTestDom((string) test()->withCookie((string) config('session.cookie'), session()->getId())
        ->get(photoTestEdit($item))
        ->assertStatus(200)
        ->getContent());
}

/**
 * 監査がちょうど 1 行で、その操作・オーナー・品目を指すことを確かめて、その行を返す。
 */
function photoTestAudit(string $action, KitchenAccount $owner, MenuItem $item): AuditLog
{
    $log = AuditLog::query()->sole();
    expect($log->action)->toBe($action)
        ->and($log->actor_type)->toBe(ActorType::KitchenOwner)
        ->and($log->actor_id)->toBe($owner->id)
        ->and($log->target_type)->toBe('menu_item')
        ->and($log->target_id)->toBe((string) $item->id);

    return $log;
}

beforeEach(function (): void {
    Storage::fake('local');
    $this->kitchen = Kitchen::factory()->create(['name' => 'おんたけ弁当']);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->otherKitchen = Kitchen::factory()->create();
    $this->actingAs($this->owner, 'kitchen');
});

describe('弁当を直す画面の写真の口', function (): void {
    it('写真の枠は、写真だけを送る multipart の form の中の、隠した file の入力の label', function (): void {
        $item = photoTestItem($this->kitchen);

        $response = $this->get(photoTestEdit($item))->assertStatus(200);
        $dom = photoTestDom((string) $response->getContent());
        $form = $dom->querySelector('form[action="'.route('kitchen.menu.photo.store', ['menuItem' => $item->id]).'"]');
        $input = $form?->querySelector('label.menu-pic--lg > input[type="file"][name="photo"]');

        expect(strtoupper((string) $form?->getAttribute('method')))->toBe('POST')
            ->and($form?->getAttribute('enctype'))->toBe('multipart/form-data')
            ->and($form?->querySelector('input[name="_token"]'))->not->toBeNull()
            ->and($form?->querySelector('[x-data="photoPicker"]'))->not->toBeNull()
            // 押すとすぐ選べる（枠そのものが入力の label）。入力は見えなくして、枠の字が名前になる
            ->and($input?->getAttribute('accept'))->toBe('image/*')
            ->and($input?->getAttribute('class'))->toBe('sr')
            ->and($input?->getAttribute('x-on:change'))->toBe('pick')
            ->and(trim((string) $input?->closest('label')?->textContent))->toBe('写真を入れる')
            // JS が無いときだけ出す送るボタン（requestSubmit の無いブラウザも押す）
            ->and($form?->querySelector('button[type="submit"][data-submit-fallback][x-show="fallback"]'))->not->toBeNull()
            // 写真の無い品目に消す口は無い（写真を上げる口と消す口は同じ URL なので、「ほかの操作」の中で見る）
            ->and($dom->querySelector('details.menu-more form[action="'.route('kitchen.menu.photo.destroy', ['menuItem' => $item->id]).'"]'))->toBeNull()
            // 前の写真の画面へのリンクは無い
            ->and($dom->querySelector('a[href="'.route('kitchen.menu.photo', ['menuItem' => $item->id]).'"]'))->toBeNull();
    });

    it('写真があるときは、配信の URL で見せて枠の名前を「写真を替える」にし、消す口を「ほかの操作」の「この弁当を消す」の上に出す', function (): void {
        $item = photoTestItem($this->kitchen);
        $image = photoTestSeed($item);

        $dom = photoTestDom((string) $this->get(photoTestEdit($item))->assertStatus(200)->getContent());
        $label = $dom->querySelector('label.menu-pic--lg');
        // 写真を上げる口と消す口、弁当を直す口と消す口はそれぞれ同じ URL なので、「ほかの操作」の中で見る
        $photoDelete = $dom->querySelector('details.menu-more form[action="'.route('kitchen.menu.photo.destroy', ['menuItem' => $item->id]).'"]');
        $itemDelete = $dom->querySelector('details.menu-more form[action="'.route('kitchen.menu.destroy', ['menuItem' => $item->id]).'"]');

        expect($label?->querySelector('img.photo')?->getAttribute('src'))->toBe(url('/p/'.$image->public_key.'.jpg'))
            ->and($label?->querySelector('img.photo')?->getAttribute('alt'))->toBe('写真を替える')
            ->and($photoDelete?->querySelector('input[name="_method"][value="DELETE"]'))->not->toBeNull()
            ->and($photoDelete?->closest('details.menu-more'))->not->toBeNull()
            ->and(trim((string) $photoDelete?->querySelector('button [x-text="text"]')?->textContent))->toBe('写真を消す')
            ->and($photoDelete !== null && $itemDelete !== null && ($photoDelete->compareDocumentPosition($itemDelete) & Node::DOCUMENT_POSITION_FOLLOWING) !== 0)->toBeTrue();
    });

    it('運営が止めた写真は見せず、止めていることを出す', function (): void {
        $item = photoTestItem($this->kitchen);
        $image = photoTestSeed($item);
        $image->forceFill(['disabled_at' => now()])->save();

        $response = $this->get(photoTestEdit($item))->assertStatus(200);

        expect(photoTestDom((string) $response->getContent())->querySelector('img.photo'))->toBeNull();
        $response->assertSee('この写真は止めています')->assertSee('写真を替える')->assertDontSee($image->public_key);
    });

    it('写真を配らない店（止めた店・差し戻し）では、写真を出さず「いまは配っていません」と出す', function (Closure $state): void {
        $item = photoTestItem($this->kitchen);
        $image = photoTestSeed($item);
        StateWrites::run(fn () => $this->kitchen->forceFill($state())->save());

        $response = $this->get(photoTestEdit($item))->assertStatus(200);

        expect(photoTestDom((string) $response->getContent())->querySelector('img.photo'))->toBeNull();
        $response->assertSee('いまは配っていません')->assertDontSee($image->public_key)->assertSee('写真を消す');
    })->with([
        '止めた店' => [fn (): array => ['status' => KitchenStatus::Suspended, 'approved_via' => ApprovedVia::Auto, 'suspended_at' => now()]],
        '差し戻し' => [fn (): array => ['status' => KitchenStatus::Rejected, 'approved_via' => null, 'published_at' => null]],
    ]);

    it('上げた後の知らせと断る文は、写真の枠の下（品名の欄より前）に出す', function (): void {
        $item = photoTestItem($this->kitchen);

        photoTestPost($item, photoTestUpload(photoTestJpeg()));
        $dom = photoTestEditDom($item);
        $notice = $dom->querySelector('.notice[role="status"]');
        $name = $dom->querySelector('#f-name');

        expect(trim((string) $notice?->textContent))->toBe('写真を入れました')
            ->and($notice?->previousElementSibling?->getAttribute('action'))->toBe(route('kitchen.menu.photo.store', ['menuItem' => $item->id]))
            ->and($notice !== null && $name !== null && ($notice->compareDocumentPosition($name) & Node::DOCUMENT_POSITION_FOLLOWING) !== 0)->toBeTrue();

        photoTestPost($item, photoTestUpload('これは写真ではありません'))->assertRedirect(photoTestEdit($item));
        $dom = photoTestEditDom($item);
        $input = $dom->querySelector('#f-photo');

        expect(trim((string) $dom->querySelector('#f-photo-err')?->textContent))->toBe('＊写真は JPEG にしてください')
            ->and($input?->getAttribute('aria-invalid'))->toBe('true')
            ->and($input?->getAttribute('aria-describedby'))->toBe('f-photo-err')
            ->and($dom->querySelector('#f-photo-err')?->closest('form')?->getAttribute('action'))->toBe(route('kitchen.menu.photo.store', ['menuItem' => $item->id]));
    });

    it('前の写真の画面の URL は、弁当を直す画面へ 301 で移す', function (): void {
        $item = photoTestItem($this->kitchen);

        $this->get(route('kitchen.menu.photo', ['menuItem' => $item->id]))
            ->assertStatus(301)
            ->assertRedirect(photoTestEdit($item));
    });
});

describe('上げる・替える', function (): void {
    it('JPEG を作り直して置き、行と監査を 1 つずつ書く', function (): void {
        $item = photoTestItem($this->kitchen);

        photoTestPost($item, photoTestUpload(photoTestJpeg()))
            ->assertRedirect(photoTestEdit($item))
            ->assertSessionHas('notice', ['for' => 'menu-photo', 'text' => '写真を入れました', 'undo' => null, 'tone' => 'ok']);

        $image = photoTestImages()->sole();
        $stored = Storage::disk('local')->get(photoTestPath($image->public_key));
        expect($stored)->toBeString()
            ->and($image->menu_item_id)->toBe($item->id)
            ->and($image->kitchen_id)->toBe($this->kitchen->id)
            ->and($image->content_type)->toBe('image/jpeg')
            ->and($image->byte_size)->toBe(strlen((string) $stored))
            ->and($image->public_key)->toMatch('/\A[A-Za-z0-9_-]{32}\z/')
            ->and(getimagesizefromstring((string) $stored)[2] ?? null)->toBe(IMAGETYPE_JPEG)
            // 一時のファイルは残らない
            ->and(photoTestFiles())->toBe([photoTestPath($image->public_key)]);

        $log = photoTestAudit('menu_item.photo_set', $this->owner, $item);
        expect($log->metadata)->toBe(['detail' => ['byteSize' => $image->byte_size, 'replaced' => false]]);
    });

    it('長い辺を 1200px に縮める（縦と横の比は保つ）。収まっていれば大きさを変えない', function (int $width, int $height, int $expectedWidth, int $expectedHeight): void {
        $item = photoTestItem($this->kitchen);

        photoTestPost($item, photoTestUpload(photoTestJpeg($width, $height)))->assertSessionHasNoErrors();

        $stored = (string) Storage::disk('local')->get(photoTestPath(photoTestImages()->sole()->public_key));
        $size = getimagesizefromstring($stored);
        expect([$size[0] ?? null, $size[1] ?? null])->toBe([$expectedWidth, $expectedHeight]);
    })->with([
        '横長' => [1600, 800, 1200, 600],
        '縦長' => [900, 2400, 450, 1200],
        'ちょうど 1200' => [1200, 900, 1200, 900],
        '小さい' => [300, 200, 300, 200],
    ]);

    it('作り直した写真に EXIF は残らない', function (): void {
        $item = photoTestItem($this->kitchen);
        $upload = photoTestJpegWithExif('GPS-35.6812-139.7671');
        // 送る物には EXIF がある
        expect($upload)->toContain('Exif')->toContain('GPS-35.6812-139.7671');

        photoTestPost($item, photoTestUpload($upload))->assertSessionHasNoErrors();

        $stored = (string) Storage::disk('local')->get(photoTestPath(photoTestImages()->sole()->public_key));
        expect($stored)->not->toContain('Exif')
            ->and($stored)->not->toContain('GPS-35.6812-139.7671')
            ->and(getimagesizefromstring($stored)[2] ?? null)->toBe(IMAGETYPE_JPEG);
    });

    it('替えると publicKey を作り直し、古いファイルを消す。行は 1 つのまま', function (): void {
        $item = photoTestItem($this->kitchen);
        $old = photoTestSeed($item);

        photoTestPost($item, photoTestUpload(photoTestJpeg(800, 600)))
            ->assertRedirect(photoTestEdit($item))
            ->assertSessionHas('notice', ['for' => 'menu-photo', 'text' => '写真を替えました', 'undo' => null, 'tone' => 'ok']);

        $image = photoTestImages()->sole();
        expect($image->id)->toBe($old->id)
            ->and($image->public_key)->not->toBe($old->public_key)
            ->and(photoTestFiles())->toBe([photoTestPath($image->public_key)]);

        $log = photoTestAudit('menu_item.photo_set', $this->owner, $item);
        expect($log->metadata)->toBe(['detail' => ['byteSize' => $image->byte_size, 'replaced' => true]]);
    });

    it('運営が止めた写真は、替えても止めたまま', function (): void {
        $item = photoTestItem($this->kitchen);
        $old = photoTestSeed($item);
        $old->forceFill(['disabled_at' => now()])->save();

        photoTestPost($item, photoTestUpload(photoTestJpeg()))->assertSessionHasNoErrors();

        expect(photoTestImages()->sole()->disabled_at)->not->toBeNull();
    });
});

describe('断る', function (): void {
    it('1MB ちょうどは通し、1 バイトでも越えたら断る', function (int $size, bool $ok): void {
        $item = photoTestItem($this->kitchen);
        // EOI の後ろを埋めて大きさをそろえる（作り直すと後ろは落ちる）
        $jpeg = photoTestJpeg();
        $content = $jpeg.str_repeat("\0", $size - strlen($jpeg));
        expect(strlen($content))->toBe($size);

        $response = photoTestPost($item, photoTestUpload($content))
            ->assertRedirect(photoTestEdit($item));

        if ($ok) {
            $response->assertSessionHasNoErrors();
            expect(photoTestImages()->count())->toBe(1);

            return;
        }

        $response->assertSessionHasErrors(['photo' => '写真は 1MB までにしてください']);
        photoTestAssertNothingStored();
    })->with([
        '1MB' => [1048576, true],
        '1MB と 1 バイト' => [1048577, false],
    ]);

    it('JPEG でない物は、名前が .jpg でも断る', function (string $content, string $name, string $message): void {
        $item = photoTestItem($this->kitchen);

        photoTestPost($item, photoTestUpload($content, $name))
            ->assertRedirect(photoTestEdit($item))
            ->assertSessionHasErrors(['photo' => $message]);

        photoTestAssertNothingStored();
    })->with([
        'JPEG を名乗る PNG' => [function (): string {
            $image = imagecreatetruecolor(20, 20);
            assert($image !== false);
            ob_start();
            imagepng($image);

            return (string) ob_get_clean();
        }, 'photo.jpg', '写真は JPEG にしてください'],
        '字だけのファイル' => ['これは写真ではありません', 'photo.jpg', '写真は JPEG にしてください'],
        'JPEG の頭だけ' => ["\xFF\xD8\xFF\xE0".str_repeat('x', 200), 'photo.jpg', '写真を読めませんでした。別の写真を選んでください'],
    ]);

    it('形は JPEG でも画素を読めない物は断り、ファイルを残さない', function (): void {
        $item = photoTestItem($this->kitchen);
        // SOF（寸法）までは読めるが、画素のデータが無い JPEG
        $jpeg = photoTestJpeg();
        $sos = strpos($jpeg, "\xFF\xDA");
        expect($sos)->toBeInt();
        $broken = substr($jpeg, 0, (int) $sos)."\xFF\xD9";
        expect(getimagesizefromstring($broken))->not->toBeFalse();

        photoTestPost($item, photoTestUpload($broken))
            ->assertSessionHasErrors(['photo' => '写真を読めませんでした。別の写真を選んでください']);

        photoTestAssertNothingStored();
    });

    it('縦か横が 4096px を越える写真は断る', function (): void {
        $item = photoTestItem($this->kitchen);

        photoTestPost($item, photoTestUpload(photoTestJpeg(4097, 16, 30)))
            ->assertSessionHasErrors(['photo' => '写真は縦と横を 4096px までにしてください']);

        expect(photoTestImages()->count())->toBe(0);
    });

    it('写真が無い・ファイルでないときは断る', function (mixed $photo): void {
        $item = photoTestItem($this->kitchen);

        photoTestPost($item, $photo)
            ->assertSessionHasErrors(['photo' => '写真を選んでください']);

        expect(photoTestImages()->count())->toBe(0);
    })->with([
        '無い' => [null],
        '字' => ['photo.jpg'],
    ]);

    it('枠（image_quota）を越える新しい写真は断る。消した品目とほかの店の写真は数えない', function (): void {
        StateWrites::run(fn () => $this->kitchen->forceFill(['image_quota' => 2])->save());
        photoTestSeed(photoTestItem($this->kitchen, '焼き鮭弁当'));
        $deleted = photoTestItem($this->kitchen, '朴葉みそ弁当');
        $deletedImage = photoTestSeed($deleted);
        $this->delete(route('kitchen.menu.destroy', ['menuItem' => $deleted->id]))->assertRedirect(route('kitchen.menu'));
        // 消した品目の写真は、枠から外れるときにファイルも消える（置き場は枠で頭打ち・P-13）
        expect(Storage::disk('local')->exists(photoTestPath($deletedImage->public_key)))->toBeFalse();
        photoTestSeed(photoTestItem($this->otherKitchen, 'よその弁当'));

        // 数えるのは焼き鮭の 1 枚だけなので、2 枚目は入る
        photoTestPost(photoTestItem($this->kitchen, '幕の内弁当'), photoTestUpload(photoTestJpeg()))->assertSessionHasNoErrors();
        $filesBefore = photoTestFiles();
        $item = photoTestItem($this->kitchen);

        photoTestPost($item, photoTestUpload(photoTestJpeg()))
            ->assertRedirect(photoTestEdit($item))
            ->assertSessionHasErrors(['photo' => '写真は店ごとに 2 枚までです']);

        expect(photoTestImages()->where('menu_item_id', $item->id)->exists())->toBeFalse()
            ->and(photoTestFiles())->toBe($filesBefore)
            // 書いた監査は、品目を消したときと 2 枚目を入れたときの 2 行だけ
            ->and(AuditLog::query()->count())->toBe(2);
    });

    it('枠いっぱいでも、替えるのは通す', function (): void {
        StateWrites::run(fn () => $this->kitchen->forceFill(['image_quota' => 1])->save());
        $item = photoTestItem($this->kitchen);
        $old = photoTestSeed($item);

        photoTestPost($item, photoTestUpload(photoTestJpeg()))->assertSessionHasNoErrors();

        expect(photoTestImages()->sole()->public_key)->not->toBe($old->public_key);
    });
});

describe('消す', function (): void {
    it('行とファイルを消し、監査を 1 行書く', function (): void {
        $item = photoTestItem($this->kitchen);
        photoTestSeed($item);

        $this->delete(route('kitchen.menu.photo.destroy', ['menuItem' => $item->id]))
            ->assertRedirect(photoTestEdit($item))
            ->assertSessionHas('notice', ['for' => 'menu-photo', 'text' => '写真を消しました', 'undo' => null, 'tone' => 'quiet']);

        expect(photoTestImages()->count())->toBe(0)
            ->and(photoTestFiles())->toBe([]);
        $log = photoTestAudit('menu_item.photo_removed', $this->owner, $item);
        expect($log->metadata)->toBeNull();
    });

    it('運営が止めた写真は、ファイルだけを消して止めた印を残す。上げ直しても止めたままで配らない', function (): void {
        $item = photoTestItem($this->kitchen);
        $image = photoTestSeed($item);
        $image->forceFill(['disabled_at' => now()])->save();

        $this->delete(route('kitchen.menu.photo.destroy', ['menuItem' => $item->id]))
            ->assertSessionHas('notice', ['for' => 'menu-photo', 'text' => '写真を消しました', 'undo' => null, 'tone' => 'quiet']);

        $kept = photoTestImages()->sole();
        expect($kept->id)->toBe($image->id)
            ->and($kept->disabled_at)->not->toBeNull()
            ->and(photoTestFiles())->toBe([]);
        photoTestAudit('menu_item.photo_removed', $this->owner, $item);

        // 消した後は止めていることだけを出し、消す口を出さない。押し直しても何も書かない
        $response = $this->get(photoTestEdit($item))->assertSee('この写真は止めています');
        expect(photoTestDom((string) $response->getContent())->querySelector('details.menu-more form[action="'.route('kitchen.menu.photo.destroy', ['menuItem' => $item->id]).'"]'))->toBeNull();
        $this->delete(route('kitchen.menu.photo.destroy', ['menuItem' => $item->id]))
            ->assertSessionHas('notice', ['for' => 'menu-photo', 'text' => 'もう消してあります', 'undo' => null, 'tone' => 'quiet']);
        expect(AuditLog::query()->count())->toBe(1);

        photoTestPost($item, photoTestUpload(photoTestJpeg()))->assertSessionHasNoErrors();

        $again = photoTestImages()->sole();
        expect($again->disabled_at)->not->toBeNull()
            ->and(photoTestFiles())->toBe([photoTestPath($again->public_key)]);
        $this->get('/p/'.$again->public_key.'.jpg')->assertStatus(404);
    });

    it('押し直し（もう無い）は、行も監査も書かず「もう消してあります」と出す', function (): void {
        $item = photoTestItem($this->kitchen);

        $this->delete(route('kitchen.menu.photo.destroy', ['menuItem' => $item->id]))
            ->assertRedirect(photoTestEdit($item))
            ->assertSessionHas('notice', ['for' => 'menu-photo', 'text' => 'もう消してあります', 'undo' => null, 'tone' => 'quiet']);

        expect(AuditLog::query()->count())->toBe(0);
    });
});

describe('品目を消す', function (): void {
    it('写真の行とファイルも消す。監査は品目を消した 1 行だけ', function (): void {
        $item = photoTestItem($this->kitchen);
        photoTestSeed($item);
        $other = photoTestSeed(photoTestItem($this->kitchen, '焼き鮭弁当'));

        $this->delete(route('kitchen.menu.destroy', ['menuItem' => $item->id]))->assertRedirect(route('kitchen.menu'));

        expect(photoTestImages()->sole()->id)->toBe($other->id)
            ->and(photoTestFiles())->toBe([photoTestPath($other->public_key)]);
        photoTestAudit('menu_item.deleted', $this->owner, $item);
    });

    it('運営が止めた写真は、ファイルだけを消して止めた印の行を残す', function (): void {
        $item = photoTestItem($this->kitchen);
        $image = photoTestSeed($item);
        $image->forceFill(['disabled_at' => now()])->save();

        $this->delete(route('kitchen.menu.destroy', ['menuItem' => $item->id]))->assertRedirect(route('kitchen.menu'));

        $kept = photoTestImages()->sole();
        expect($kept->id)->toBe($image->id)
            ->and($kept->disabled_at)->not->toBeNull()
            ->and(photoTestFiles())->toBe([]);
    });

    it('作る → 上げる → 消すを繰り返しても、置き場のファイルは増えない', function (): void {
        StateWrites::run(fn () => $this->kitchen->forceFill(['image_quota' => 1])->save());

        foreach (['一', '二', '三'] as $name) {
            $item = photoTestItem($this->kitchen, $name.'の弁当');
            photoTestPost($item, photoTestUpload(photoTestJpeg()))->assertSessionHasNoErrors();
            expect(photoTestFiles())->toHaveCount(1);

            $this->delete(route('kitchen.menu.destroy', ['menuItem' => $item->id]))->assertRedirect(route('kitchen.menu'));
            expect(photoTestFiles())->toBe([]);
        }

        expect(photoTestImages()->count())->toBe(0);
    });
});

describe('ほかの店の品目・消した品目', function (): void {
    it('前の写真の画面の URL・弁当を直す画面・上げる・消すは 404 で（301 で移さない）、写真も監査も変えない', function (string $whose): void {
        $item = $whose === 'other'
            ? photoTestItem($this->otherKitchen, 'よその店の弁当')
            : tap(photoTestItem($this->kitchen, '消した弁当'))->delete();
        $image = photoTestSeed($item);

        $this->get(route('kitchen.menu.photo', ['menuItem' => $item->id]))->assertStatus(404)->assertDontSee($image->public_key);
        $this->get(photoTestEdit($item))->assertStatus(404)->assertDontSee($image->public_key);
        photoTestPost($item, photoTestUpload(photoTestJpeg()))->assertStatus(404);
        $this->delete(route('kitchen.menu.photo.destroy', ['menuItem' => $item->id]))->assertStatus(404);

        expect(photoTestImages()->sole()->public_key)->toBe($image->public_key)
            ->and(photoTestFiles())->toBe([photoTestPath($image->public_key)])
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        'ほかの店' => ['other'],
        '消した品目' => ['deleted'],
    ]);
});

describe('CSRF', function (): void {
    it('token の無い POST・DELETE は 419 で、写真を変えない', function (): void {
        $item = photoTestItem($this->kitchen);
        $image = photoTestSeed($item);
        // テストの間は Laravel が CSRF の検査を外すので、local にして効かせる
        $this->app['env'] = 'local';

        photoTestPost($item, photoTestUpload(photoTestJpeg()))->assertStatus(419);
        $this->delete(route('kitchen.menu.photo.destroy', ['menuItem' => $item->id]))->assertStatus(419);

        expect(photoTestImages()->sole()->public_key)->toBe($image->public_key)
            ->and(photoTestFiles())->toBe([photoTestPath($image->public_key)])
            ->and(AuditLog::query()->count())->toBe(0);
    });
});
