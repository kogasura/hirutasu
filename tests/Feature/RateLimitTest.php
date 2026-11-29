<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Support\Crypto\Tokens;
use App\Support\RateLimits;
use Illuminate\Auth\GenericUser;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/*
| 名前ごとに、ログインして叩くか。
| anon_ip はログインしていない要求だけ、user はログインした要求だけを数える。
*/
dataset('rate limit names', [
    'guest_qr' => ['guest_qr', false],
    'guest_order' => ['guest_order', false],
    'anon_ip' => ['anon_ip', false],
    'user' => ['user', true],
    'menu_image_ip' => ['menu_image_ip', false],
    'menu_image_key' => ['menu_image_key', false],
    'menu_image_global' => ['menu_image_global', false],
    'login' => ['login', false],
    'signup_ip' => ['signup_ip', false],
    'signup_email' => ['signup_email', false],
    'signup_global' => ['signup_global', false],
    'password_email' => ['password_email', false],
    'password_ip' => ['password_ip', false],
]);

/**
 * throttle:<名前> を付けた仮の route を足す。中の処理が走った回数を $calls に数える。
 */
function rateLimitTestRoute(string $name, int &$calls = 0): void
{
    Route::get("/__test/rl/{$name}/{token}", function () use (&$calls): string {
        $calls++;

        return 'ok';
    })->middleware("throttle:{$name}");
}

/**
 * throttle:<名前> を付けた仮の POST の route を足す（メールで数える名前のため）。
 * route に web を付けないので CSRF は見ない。
 */
function rateLimitEmailRoute(string $name): string
{
    Route::post("/__test/rl-email/{$name}", fn (): string => 'ok')->middleware("throttle:{$name}");

    return "/__test/rl-email/{$name}";
}

/**
 * RateLimiter を今の cache の設定で作り直し、名前を定義し直す。
 * RateLimiter は最初に使うときに cache を握り、名前もその中に持つ。
 */
function rateLimitRebuild(): void
{
    app()->forgetInstance(Illuminate\Cache\RateLimiter::class);
    RateLimiter::clearResolvedInstance(Illuminate\Cache\RateLimiter::class);
    RateLimits::define();
}

/**
 * レート制限の cache を database にする（テストの既定は array）。
 */
function rateLimitUseDatabaseCache(string $table = 'cache'): void
{
    config([
        'cache.default' => 'database',
        'cache.stores.database.table' => $table,
    ]);

    rateLimitRebuild();
}

it('回数は設計書 §6-5 の値', function (): void {
    expect(config('hirutasu.rate_limits'))->toBe([
        'guest_qr' => 1200,
        'guest_order' => 120,
        'anon_ip' => 300,
        'user' => 600,
        'menu_image_ip' => 600,
        'menu_image_key' => 60,
        'menu_image_global' => 300,
        'login' => 5,
        'signup_ip' => 10,
        'signup_email' => 3,
        'signup_global' => 200,
        'password_email' => 3,
        'password_ip' => 10,
    ]);
});

it(':dataset は上限までは通り、次の 1 回が 429', function (string $name, bool $login): void {
    // その名前の回数だけを小さくする（違う名前の回数を読んでいれば 429 にならない）
    config(["hirutasu.rate_limits.{$name}" => 3]);
    rateLimitTestRoute($name);

    if ($login) {
        $this->actingAs(new GenericUser(['id' => 1]));
    }

    foreach (range(1, 3) as $_) {
        $this->get("/__test/rl/{$name}/token-1")->assertOk();
    }

    $this->get("/__test/rl/{$name}/token-1")->assertStatus(429);
})->with('rate limit names');

it(':dataset は 1 分たてば、また通る', function (string $name): void {
    config(["hirutasu.rate_limits.{$name}" => 1]);
    rateLimitTestRoute($name);

    $this->get("/__test/rl/{$name}/token-1")->assertOk();
    $this->get("/__test/rl/{$name}/token-1")->assertStatus(429);

    $this->travel(61)->seconds();

    $this->get("/__test/rl/{$name}/token-1")->assertOk();
})->with(['guest_qr', 'login']);

it(':dataset は 1 時間で数え、1 分では戻らず、1 時間たてば、また通る', function (string $name): void {
    config(["hirutasu.rate_limits.{$name}" => 1]);
    rateLimitTestRoute($name);

    $this->get("/__test/rl/{$name}/token-1")->assertOk();
    $this->get("/__test/rl/{$name}/token-1")->assertStatus(429);

    $this->travel(61)->seconds();
    $this->get("/__test/rl/{$name}/token-1")->assertStatus(429);

    $this->travel(1)->hours();
    $this->get("/__test/rl/{$name}/token-1")->assertOk();
})->with(['signup_ip', 'signup_email', 'signup_global', 'password_email', 'password_ip']);

it(':dataset はトークンごとに数える', function (string $name): void {
    config(["hirutasu.rate_limits.{$name}" => 1]);
    rateLimitTestRoute($name);

    $this->get("/__test/rl/{$name}/token-1")->assertOk();
    $this->get("/__test/rl/{$name}/token-1")->assertStatus(429);
    $this->get("/__test/rl/{$name}/token-2")->assertOk();
})->with(['guest_qr', 'guest_order', 'menu_image_key']);

it(':dataset は IP ごとに数える', function (string $name): void {
    config(["hirutasu.rate_limits.{$name}" => 1]);
    rateLimitTestRoute($name);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);
    $this->get("/__test/rl/{$name}/token-1")->assertOk();
    $this->get("/__test/rl/{$name}/token-2")->assertStatus(429);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2']);
    $this->get("/__test/rl/{$name}/token-1")->assertOk();
})->with(['anon_ip', 'menu_image_ip', 'signup_ip', 'password_ip']);

it('user はユーザーごとに数える', function (): void {
    config(['hirutasu.rate_limits.user' => 1]);
    rateLimitTestRoute('user');

    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/__test/rl/user/token-1')->assertOk();
    $this->get('/__test/rl/user/token-1')->assertStatus(429);

    $this->actingAs(new GenericUser(['id' => 2]));
    $this->get('/__test/rl/user/token-1')->assertOk();
});

it('user は、オーナーと運営者で id が同じでも別に数える', function (): void {
    config(['hirutasu.rate_limits.user' => 1]);
    rateLimitTestRoute('user');
    $owner = KitchenAccount::factory()->create();
    $operator = Operator::factory()->create(['id' => $owner->id]);

    $this->actingAs($owner, 'kitchen');
    $this->get('/__test/rl/user/token-1')->assertOk();
    $this->get('/__test/rl/user/token-1')->assertStatus(429);

    // オーナーのログインを外し、同じ id の運営者で入る
    Auth::forgetGuards();
    $this->actingAs($operator, 'operator');
    $this->get('/__test/rl/user/token-1')->assertOk();
    $this->get('/__test/rl/user/token-1')->assertStatus(429);
});

it('user のキーは guard の名前と id', function (string $model, string $guard): void {
    rateLimitUseDatabaseCache();
    rateLimitTestRoute('user');
    /** @var KitchenAccount|Operator $user */
    $user = $model::factory()->create();

    $this->actingAs($user, $guard)->get('/__test/rl/user/token-1')->assertOk();

    $keys = DB::table('cache')->pluck('key')->all();
    expect($keys)->toContain(config('cache.prefix').md5('user'.$guard.'|'.$user->id));
})->with([
    'オーナー' => [KitchenAccount::class, 'kitchen'],
    '運営者' => [Operator::class, 'operator'],
]);

it('anon_ip は運営者でログインした要求も数えない', function (): void {
    config(['hirutasu.rate_limits.anon_ip' => 1]);
    rateLimitTestRoute('anon_ip');

    $this->actingAs(Operator::factory()->create(), 'operator');

    foreach (range(1, 3) as $_) {
        $this->get('/__test/rl/anon_ip/token-1')->assertOk();
    }
});

it(':dataset はメールごとに数える', function (string $name): void {
    config(["hirutasu.rate_limits.{$name}" => 1]);
    $url = rateLimitEmailRoute($name);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);
    $this->post($url, ['email' => 'a@example.jp'])->assertOk();
    $this->post($url, ['email' => 'a@example.jp'])->assertStatus(429);

    // 違うメールは別に数える。同じメールは IP を替えても同じに数える
    $this->post($url, ['email' => 'b@example.jp'])->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2']);
    $this->post($url, ['email' => 'a@example.jp'])->assertStatus(429);
})->with(['signup_email', 'password_email']);

it('login はメールと IP の組ごとに数える', function (): void {
    config(['hirutasu.rate_limits.login' => 1]);
    $url = rateLimitEmailRoute('login');

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);
    $this->post($url, ['email' => 'a@example.jp'])->assertOk();
    $this->post($url, ['email' => 'a@example.jp'])->assertStatus(429);

    // 違うメールは別に数える
    $this->post($url, ['email' => 'b@example.jp'])->assertOk();

    // 同じメールでも、違う IP は別に数える
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2']);
    $this->post($url, ['email' => 'a@example.jp'])->assertOk();
});

it(':dataset は大小・全角と半角・前後の空白の違うメールを同じに数える', function (string $name, string $variant): void {
    config(["hirutasu.rate_limits.{$name}" => 1]);
    $url = rateLimitEmailRoute($name);

    $this->post($url, ['email' => 'owner@example.jp'])->assertOk();
    $this->post($url, ['email' => $variant])->assertStatus(429);
})->with(['login', 'signup_email', 'password_email'])->with([
    '大文字' => 'OWNER@EXAMPLE.JP',
    '大小の混ざり' => 'Owner@Example.Jp',
    '前後の半角の空白' => "\t owner@example.jp ",
    '前後の全角の空白' => "\u{3000}owner@example.jp\u{3000}",
    'ゼロ幅の字と改行' => "\u{200B}OWNER@example.jp\n",
    '全角の英字' => 'ｏｗｎｅｒ＠ｅｘａｍｐｌｅ．ｊｐ',
    '全角の大文字と半角の混ざり' => 'ＯＷＮＥＲ@example.jp',
]);

it(':dataset はメールが無い・空・文字列でない要求を、IP ごとに 1 つに数える', function (string $name): void {
    config(["hirutasu.rate_limits.{$name}" => 1]);
    $url = rateLimitEmailRoute($name);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);
    $this->post($url)->assertOk();
    $this->post($url, ['email' => ['a@example.jp']])->assertStatus(429);
    $this->post($url, ['email' => '   '])->assertStatus(429);
    $this->post($url, ['email' => "\u{3000}"])->assertStatus(429);

    // メールのある要求は巻き込まない
    $this->post($url, ['email' => 'a@example.jp'])->assertOk();

    // 別の IP の、メールの無い要求も巻き込まない（空で送るだけで、全員の数えを使い切られない）
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2']);
    $this->post($url)->assertOk();
    $this->post($url)->assertStatus(429);
})->with(['login', 'signup_email', 'password_email']);

it(':dataset のメールの無い要求のキーは none と IP', function (string $name): void {
    rateLimitUseDatabaseCache();
    $url = rateLimitEmailRoute($name);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->post($url)
        ->assertOk();

    // Laravel は名前とキーを md5 にして数える
    expect(DB::table('cache')->pluck('key')->all())->toContain(config('cache.prefix').md5($name.'none|10.0.0.1'));
})->with(['login', 'signup_email', 'password_email']);

it(':dataset のキーはメールの HMAC で、cache に生のメールが無い', function (string $name, Closure $expectedKey): void {
    rateLimitUseDatabaseCache();
    $url = rateLimitEmailRoute($name);
    $email = 'Raw.Owner+tag@Example.jp';

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->post($url, ['email' => " {$email} "])
        ->assertOk();

    $rows = DB::table('cache')->get(['key', 'value']);
    expect($rows)->not->toBeEmpty();

    foreach ($rows as $row) {
        foreach ([$email, mb_strtolower($email)] as $raw) {
            expect((string) $row->key)->not->toContain($raw)
                ->and((string) $row->value)->not->toContain($raw);
        }
    }

    // Laravel は名前とキーを md5 にして数える。キーがメールの HMAC なら、この名前の行がある
    $hmac = app(Tokens::class)->hash(mb_strtolower($email));
    expect($rows->pluck('key')->all())->toContain(config('cache.prefix').md5($name.$expectedKey($hmac)));
})->with([
    'login' => ['login', fn (string $hmac): string => $hmac.'|10.0.0.1'],
    'signup_email' => ['signup_email', fn (string $hmac): string => $hmac],
    'password_email' => ['password_email', fn (string $hmac): string => $hmac],
]);

it(':dataset はトークンも IP もメールも問わず、全体で 1 つに数える', function (string $name): void {
    config(["hirutasu.rate_limits.{$name}" => 1]);
    rateLimitTestRoute($name);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);
    $this->get("/__test/rl/{$name}/token-1?email=a@example.jp")->assertOk();

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2']);
    $this->get("/__test/rl/{$name}/token-2?email=b@example.jp")->assertStatus(429);
})->with(['menu_image_global', 'signup_global']);

it(':dataset は数えない側の要求を数えない', function (string $name, bool $login): void {
    config(["hirutasu.rate_limits.{$name}" => 1]);
    rateLimitTestRoute($name);

    if ($login) {
        $this->actingAs(new GenericUser(['id' => 1]));
    }

    foreach (range(1, 3) as $_) {
        $this->get("/__test/rl/{$name}/token-1")->assertOk();
    }
})->with([
    'anon_ip はログインした要求' => ['anon_ip', true],
    'user はログインしていない要求' => ['user', false],
]);

it('同じ IP でも、ログインした人は未ログインの上限に巻き込まれない', function (): void {
    config(['hirutasu.rate_limits.anon_ip' => 1]);
    Route::get('/__test/rl/both', fn (): string => 'ok')->middleware(['throttle:anon_ip', 'throttle:user']);

    $this->get('/__test/rl/both')->assertOk();
    $this->get('/__test/rl/both')->assertStatus(429);

    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/__test/rl/both')->assertOk();
});

it(':dataset のキーはトークンの HMAC で、cache に生のトークンが無い', function (string $name): void {
    rateLimitUseDatabaseCache();
    rateLimitTestRoute($name);
    $token = Tokens::generate();

    $this->get("/__test/rl/{$name}/{$token}")->assertOk();

    $rows = DB::table('cache')->get(['key', 'value']);
    expect($rows)->not->toBeEmpty();

    foreach ($rows as $row) {
        expect((string) $row->key)->not->toContain($token)
            ->and((string) $row->value)->not->toContain($token);
    }

    // Laravel は名前とキーを md5 にして数える。キーが HMAC なら、この名前の行がある
    $expected = config('cache.prefix').md5($name.app(Tokens::class)->hash($token));
    expect($rows->pluck('key')->all())->toContain($expected);
})->with(['guest_qr', 'guest_order', 'menu_image_key']);

it(':dataset は cache に書けないとき 503 で、中の処理を通さない', function (string $name, bool $login): void {
    Exceptions::fake();
    rateLimitUseDatabaseCache('no_such_cache_table');
    $calls = 0;
    rateLimitTestRoute($name, $calls);

    if ($login) {
        $this->actingAs(new GenericUser(['id' => 1]));
    }

    $this->get("/__test/rl/{$name}/token-1")->assertStatus(503);

    expect($calls)->toBe(0);
    Exceptions::assertReported(QueryException::class);
})->with('rate limit names');

it('cache が動いていれば、中の処理（controller）の 500 を 503 に変えない', function (): void {
    // controller の例外は、throttle に届く前に Routing\Pipeline が 500 の返事に変える
    rateLimitUseDatabaseCache();
    Route::get('/__test/rl/boom/{token}', function (): never {
        throw new RuntimeException('テストのための失敗です。');
    })->middleware('throttle:guest_qr');

    $this->get('/__test/rl/boom/token-1')->assertStatus(500);
});

it('中の処理が済んだ後で数えが落ちたら、済んだ返事を残りの回数のヘッダ無しで返す', function (): void {
    Exceptions::fake();

    // controller が通った後だけ、読むと落ちる cache
    $store = new class extends ArrayStore
    {
        public bool $broken = false;

        public function get($key): mixed
        {
            if ($this->broken) {
                throw new RuntimeException('テストのための cache の失敗です。');
            }

            return parent::get($key);
        }
    };
    Cache::extend('rl_flaky', fn () => Cache::repository($store));
    config([
        'cache.stores.rl_flaky' => ['driver' => 'rl_flaky'],
        'cache.limiter' => 'rl_flaky',
    ]);
    rateLimitRebuild();

    Route::get('/__test/rl/after/{token}', function () use ($store): string {
        $store->broken = true;

        return '注文が通りました';
    })->middleware('throttle:guest_qr');

    $this->get('/__test/rl/after/token-1')
        ->assertOk()
        ->assertSeeText('注文が通りました')
        ->assertHeaderMissing('X-RateLimit-Limit')
        ->assertHeaderMissing('X-RateLimit-Remaining');

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'テストのための cache の失敗です。');
});
