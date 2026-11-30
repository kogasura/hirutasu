<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use App\Support\StateWrites;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
| Feature と Guard のテストは Laravel のアプリを起こす TestCase の上で走らせる。
| Guard は route の一覧（Route::getRoutes()）を見るのでアプリが要る。DB を使うファイルは RefreshDatabase を足す。
| Unit のテストは素の PHPUnit の TestCase のまま（アプリを起こさない）。
*/
pest()->extend(TestCase::class)->in('Feature', 'Guard');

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
