<?php

declare(strict_types=1);

use App\Auth\ActiveEloquentUserProvider;
use App\Models\KitchenAccount;
use App\Models\Operator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/*
| 止めたログイン（disabled_at）と消したログインは、guard から引けない（設計書 §6-1 O-7・§11-4 の 9・§11-5 の 5）。
| テストの中では guard が前の要求の利用者を覚えたままなので、要求の間で Auth::forgetGuards() を呼び、
| 次の要求（セッションか cookie から引き直す）をまねる。
*/

// [モデル, guard]
$activeProviderUsers = [
    'オーナー' => [KitchenAccount::class, 'kitchen'],
    '運営者' => [Operator::class, 'operator'],
];

// [モデル, guard, 引けなくする操作]
$activeProviderCases = [
    'オーナーを止める' => [KitchenAccount::class, 'kitchen', fn (KitchenAccount|Operator $user) => $user->forceFill(['disabled_at' => now()])->save()],
    'オーナーを消す' => [KitchenAccount::class, 'kitchen', fn (KitchenAccount|Operator $user) => $user->delete()],
    '運営者を止める' => [Operator::class, 'operator', fn (KitchenAccount|Operator $user) => $user->forceFill(['disabled_at' => now()])->save()],
];

beforeEach(function (): void {
    // 2 つの guard で、誰がログインしているかを返す仮の route。
    // id() は利用者を引けないとセッションの値を返すので、user() で見る
    Route::middleware('web')->get('/__test/active/who', fn () => response()->json([
        'kitchen' => Auth::guard('kitchen')->user()?->getAuthIdentifier(),
        'operator' => Auth::guard('operator')->user()?->getAuthIdentifier(),
    ]));

    // その guard でログインさせる仮の route（remember は「ログインしたまま」）
    Route::middleware('web')->get('/__test/active/login/{guard}/{id}/{remember}', function (string $guard, string $id, string $remember) {
        Auth::guard($guard)->loginUsingId((int) $id, $remember === '1');

        return response()->json(['id' => Auth::guard($guard)->id()]);
    });
});

/**
 * ログインしていない形に戻す（覚えている利用者とセッションを捨てる）。cookie は次の要求で送る物だけになる。
 */
function activeProviderForgetLogin(): void
{
    Auth::forgetGuards();
    app('session.store')->flush();
}

it('2 つの provider は active_eloquent で作る', function (string $guard): void {
    expect(Auth::guard($guard)->getProvider())->toBeInstanceOf(ActiveEloquentUserProvider::class);
})->with(['kitchen', 'operator']);

it('止めていないログインは、ログインの後の要求でもログインしている', function (string $model, string $guard): void {
    /** @var KitchenAccount|Operator $user */
    $user = $model::factory()->create();

    $this->get("/__test/active/login/{$guard}/{$user->id}/0")->assertOk()->assertExactJson(['id' => $user->id]);
    Auth::forgetGuards();

    $this->get('/__test/active/who')->assertOk()->assertJsonPath($guard, $user->id);
})->with($activeProviderUsers);

it(':dataset と、次の要求でログインしていない扱い', function (string $model, string $guard, Closure $disable): void {
    /** @var KitchenAccount|Operator $user */
    $user = $model::factory()->create();

    $this->get("/__test/active/login/{$guard}/{$user->id}/0")->assertOk()->assertExactJson(['id' => $user->id]);
    Auth::forgetGuards();
    $this->get('/__test/active/who')->assertOk()->assertJsonPath($guard, $user->id);

    $disable($user);
    Auth::forgetGuards();

    $this->get('/__test/active/who')->assertOk()->assertExactJson(['kitchen' => null, 'operator' => null]);
})->with($activeProviderCases);

it(':dataset と、「ログインしたまま」の cookie からも引けない', function (string $model, string $guard, Closure $disable): void {
    /** @var KitchenAccount|Operator $user */
    $user = $model::factory()->create();
    $recallerName = Auth::guard($guard)->getRecallerName();

    $recaller = $this->get("/__test/active/login/{$guard}/{$user->id}/1")->assertOk()->getCookie($recallerName);
    expect($recaller)->not->toBeNull();

    // セッションを捨てても、cookie だけで入れる（cookie が効いていることを先に確かめる）
    activeProviderForgetLogin();
    $this->withCookie($recallerName, (string) $recaller?->getValue())
        ->get('/__test/active/who')->assertOk()->assertJsonPath($guard, $user->id);

    $disable($user);
    activeProviderForgetLogin();

    $this->withCookie($recallerName, (string) $recaller?->getValue())
        ->get('/__test/active/who')->assertOk()->assertExactJson(['kitchen' => null, 'operator' => null]);
})->with($activeProviderCases);

it(':dataset と、メールとパスワードでも引けない', function (string $model, string $guard, Closure $disable): void {
    /** @var KitchenAccount|Operator $user */
    $user = $model::factory()->create(['email' => 'user@example.jp', 'password' => 'correct-horse-1']);
    $credentials = ['email' => 'user@example.jp', 'password' => 'correct-horse-1'];

    expect(Auth::guard($guard)->validate($credentials))->toBeTrue();

    $disable($user);

    expect(Auth::guard($guard)->validate($credentials))->toBeFalse();
    expect(Auth::guard($guard)->attempt($credentials))->toBeFalse();
    expect(Auth::guard($guard)->check())->toBeFalse();
})->with($activeProviderCases);

it('オーナーの「ログインしたまま」の cookie は 30 日で切れる', function (): void {
    $owner = KitchenAccount::factory()->create();
    $this->freezeTime();

    $recaller = $this->get("/__test/active/login/kitchen/{$owner->id}/1")
        ->assertOk()
        ->getCookie(Auth::guard('kitchen')->getRecallerName(), decrypt: false);

    expect($recaller?->getExpiresTime())->toBe(now()->addDays(30)->getTimestamp());
});
