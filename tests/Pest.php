<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\KitchenAccount;
use App\Models\MenuItemImage;
use App\Models\Scopes\KitchenScope;
use App\Support\StateWrites;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
| Feature と Guard のテストは Laravel のアプリを起こす TestCase の上で走らせる。
| Guard は route の一覧（Route::getRoutes()）を見るのでアプリが要る。DB を使うファイルは RefreshDatabase を足す。
| Unit のテストは素の PHPUnit の TestCase のまま（アプリを起こさない）。
*/
pest()->extend(TestCase::class)->in('Feature', 'Guard');

/** 全部の画面が読む CSS（layouts/app.blade.php の link と同じ順）。fonts.css と print.css は入れない */
const SCREEN_CSS_FILES = ['base.css', 'components.css', 'screens.css'];

/**
 * 画面の CSS（SCREEN_CSS_FILES）を読む順につないだ中身。注釈は外さない。アプリを起こさずに読む（DesignSystemTest のため）。
 */
function screenCss(): string
{
    return implode("\n", array_map(fn (string $file): string => (string) file_get_contents(dirname(__DIR__).'/public/css/'.$file), SCREEN_CSS_FILES));
}

/**
 * 決まった状態のエラー画面を出す（419・429・500 は仮の route で起こす。503 はメンテ中にする）。
 *
 * @param  array<string, string>  $headers
 */
function uiFoundationErrorPage(TestCase $test, int $status, array $headers = []): TestResponse
{
    return match ($status) {
        404 => $test->get('/no-such-page', $headers),
        419 => (function () use ($test, $headers): TestResponse {
            Route::get('/__test/expired', fn () => abort(419));

            return $test->get('http://localhost/__test/expired', $headers);
        })(),
        429 => (function () use ($test, $headers): TestResponse {
            Route::get('/__test/many', fn () => abort(429));

            return $test->get('/__test/many', $headers);
        })(),
        500 => (function () use ($test, $headers): TestResponse {
            config(['app.debug' => false]);
            Route::get('/__test/boom', function (): never {
                throw new RuntimeException('テストのための失敗です。');
            });

            return $test->get('/__test/boom', $headers);
        })(),
        503 => (function () use ($test, $headers): TestResponse {
            app()->maintenanceMode()->activate([]);

            try {
                return $test->get('/', $headers);
            } finally {
                app()->maintenanceMode()->deactivate();
            }
        })(),
        default => throw new InvalidArgumentException("用意の無い状態です: {$status}"),
    };
}

/**
 * 店のオーナーのログインを止める（disabled_at を書く）。LoginTest と PasswordResetTest で使う。
 */
function kitchenDisable(KitchenAccount $account): void
{
    StateWrites::run(fn () => $account->forceFill(['disabled_at' => now()])->save());
}

/**
 * 運営者のメールのリンク（/ops/welcome・/ops/reset）から、url・token・email を取り出す。
 *
 * @return array{url: string, token: string, email: string}
 */
function opsLinkFromUrl(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $token = $query['token'] ?? null;
    $email = $query['email'] ?? null;
    assert(is_string($token) && is_string($email));

    return ['url' => $url, 'token' => $token, 'email' => $email];
}

/**
 * 運営者のメールのリンクを開いて（GET）から、token と email を POST する。
 *
 * @param  array{url: string, token: string, email: string}  $link
 * @param  array<string, string>  $extra
 */
function opsLinkPost(string $path, array $link, array $extra = []): TestResponse
{
    test()->get($link['url'])->assertOk();

    return test()->post($path, [
        '_token' => session()->token(),
        'token' => $link['token'],
        'email' => $link['email'],
        ...$extra,
    ]);
}

/*
| 品目の写真のテスト（MenuPhotoTest・MenuCreatePhotoTest）で共にする道具。ファイルは local の disk を偽物にして見る。
| テストの中は店の文脈が無いので、写真は scope を外して引く。
*/

/**
 * 写真の行を scope を外して引く。
 *
 * @return Builder<MenuItemImage>
 */
function photoTestImages(): Builder
{
    return MenuItemImage::query()->withoutGlobalScope(KitchenScope::class);
}

/**
 * GD で作った JPEG の中身（左上から右下へ色が変わる絵）。
 */
function photoTestJpeg(int $width = 640, int $height = 480, int $quality = 90): string
{
    $image = imagecreatetruecolor($width, $height);
    assert($image !== false);

    for ($y = 0; $y < $height; $y += 16) {
        $color = imagecolorallocate($image, $y % 256, (int) ($y / 2) % 256, 200);
        assert($color !== false);
        imagefilledrectangle($image, 0, $y, $width - 1, $y + 15, $color);
    }

    ob_start();
    imagejpeg($image, null, $quality);

    return (string) ob_get_clean();
}

/**
 * 送るファイル。中身から形を読む本物の UploadedFile にする（UploadedFile::fake は名前の拡張子で形を答えるので使わない）。
 * ブラウザが名乗る形は、いつも image/jpeg にする（名乗りを信じないことを見る）。
 */
function photoTestUpload(string $content, string $name = 'photo.jpg'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'photo-test-');
    assert($path !== false);
    file_put_contents($path, $content);
    // テストが終われば一時のファイルを消す
    register_shutdown_function(static fn (): bool => @unlink($path));

    return new UploadedFile($path, $name, 'image/jpeg', UPLOAD_ERR_OK, true);
}

/**
 * 写真のファイルの置き場（local の disk の中）。
 */
function photoTestPath(string $publicKey): string
{
    return 'menu/'.$publicKey.'.jpg';
}

/**
 * 写真の置き場にあるファイル（一時のファイルも含む）。
 *
 * @return list<string>
 */
function photoTestFiles(): array
{
    return Storage::disk('local')->allFiles('menu');
}

/**
 * 断ったときに、写真の行もファイルも監査も残っていないことを確かめる。
 */
function photoTestAssertNothingStored(): void
{
    expect(photoTestImages()->count())->toBe(0)
        ->and(photoTestFiles())->toBe([])
        ->and(AuditLog::query()->count())->toBe(0);
}
