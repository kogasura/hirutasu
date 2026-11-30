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
