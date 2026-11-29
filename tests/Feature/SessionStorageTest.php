<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Support\Session\NoTrackingDatabaseSessionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/*
| セッションの表（sessions）に、誰か・IP・ブラウザを書かない（設計書 §10-5・D-30・U-78）。
| テストの既定は array の driver なので、database にしてから要求を流す。
*/

beforeEach(function (): void {
    config(['session.driver' => 'database']);

    // セッションに 1 つ書くだけの仮の route
    Route::middleware('web')->get('/__test/session/touch', function (): string {
        session()->put('touched', true);

        return 'ok';
    });

    // その guard でログインさせる仮の route
    Route::middleware('web')->get('/__test/session/login/{guard}/{id}', function (string $guard, string $id): string {
        Auth::guard($guard)->loginUsingId((int) $id);

        return 'ok';
    });
});

/**
 * sessions の全部の行の、誰か・IP・ブラウザの列。
 *
 * @return list<array{user_id: mixed, ip_address: mixed, user_agent: mixed}>
 */
function sessionTrackingColumns(): array
{
    return DB::table('sessions')
        ->get(['user_id', 'ip_address', 'user_agent'])
        ->map(fn (object $row): array => (array) $row)
        ->all();
}

it('database の driver は、名前のまま、書かない handler に替えてある', function (): void {
    expect(app('session')->driver()->getHandler())->toBeInstanceOf(NoTrackingDatabaseSessionHandler::class);
});

it('ログインしていない要求の行に、IP とブラウザが無い', function (): void {
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeader('User-Agent', 'TestBrowser/1.0')
        ->get('/__test/session/touch')
        ->assertOk();

    expect(sessionTrackingColumns())->toBe([
        ['user_id' => null, 'ip_address' => null, 'user_agent' => null],
    ]);
});

it(':dataset でログインした後も、行に誰か・IP・ブラウザが無い', function (string $model, string $guard): void {
    /** @var KitchenAccount|Operator $user */
    $user = $model::factory()->create();

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeader('User-Agent', 'TestBrowser/1.0')
        ->get("/__test/session/login/{$guard}/{$user->id}")
        ->assertOk();

    // ログインの印はセッションの中身にある（行は確かにこのログインの物）
    $sessionId = (string) $response->getCookie(config()->string('session.cookie'))?->getValue();
    $payload = DB::table('sessions')->where('id', $sessionId)->value('payload');
    $data = json_decode(base64_decode((string) $payload), true);
    expect($data)->toHaveKey(Auth::guard($guard)->getName(), $user->id);

    // 次の要求（同じセッションの書き直し）でも書かない
    Auth::forgetGuards();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])
        ->withHeader('User-Agent', 'TestBrowser/2.0')
        ->withCookie(config()->string('session.cookie'), $sessionId)
        ->get('/__test/session/touch')
        ->assertOk();

    expect(DB::table('sessions')->where('id', $sessionId)->exists())->toBeTrue();
    expect(sessionTrackingColumns())->each->toBe(['user_id' => null, 'ip_address' => null, 'user_agent' => null]);
})->with([
    'オーナー' => [KitchenAccount::class, 'kitchen'],
    '運営者' => [Operator::class, 'operator'],
]);

it('前の handler が値を書いた行も、次の要求で NULL に書き直す', function (): void {
    $response = $this->get('/__test/session/touch')->assertOk();
    $sessionId = (string) $response->getCookie(config()->string('session.cookie'))?->getValue();

    // 前の handler（Laravel の database の driver）が書いた形にする
    $owner = KitchenAccount::factory()->create();
    DB::table('sessions')->where('id', $sessionId)->update([
        'user_id' => $owner->id,
        'ip_address' => '203.0.113.7',
        'user_agent' => 'OldBrowser/1.0',
    ]);
    expect(sessionTrackingColumns())->toBe([
        ['user_id' => $owner->id, 'ip_address' => '203.0.113.7', 'user_agent' => 'OldBrowser/1.0'],
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])
        ->withHeader('User-Agent', 'TestBrowser/2.0')
        ->withCookie(config()->string('session.cookie'), $sessionId)
        ->get('/__test/session/touch')
        ->assertOk();

    expect(DB::table('sessions')->where('id', $sessionId)->exists())->toBeTrue();
    expect(sessionTrackingColumns())->toBe([
        ['user_id' => null, 'ip_address' => null, 'user_agent' => null],
    ]);
});
