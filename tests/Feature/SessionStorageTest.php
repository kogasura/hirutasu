<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Operator;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use App\Support\Session\NoTrackingDatabaseSessionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/*
| セッションの表（sessions）に、誰か・IP・ブラウザを書かない（設計書 §10-5・D-30・U-78）。
| 中身（payload）は暗号にし、URL のトークンを生で残さない（StartSession が GET の URL を _previous.url に書くため）。
| テストの既定は array の driver なので、database にしてから要求を流す。
*/

beforeEach(function (): void {
    // 手元の .env の SESSION_ENCRYPT に頼らない（既定が true であることは下の試験が見る）
    config(['session.driver' => 'database', 'session.encrypt' => true]);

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

/**
 * sessions の行の payload を、暗号を解いて読む（書いた側と同じ APP_KEY で）。
 *
 * @return array<string, mixed>
 */
function sessionPayload(string $sessionId): array
{
    $payload = (string) DB::table('sessions')->where('id', $sessionId)->value('payload');
    $data = json_decode((string) app('encrypter')->decrypt(base64_decode($payload)), true);

    return is_array($data) ? $data : [];
}

/**
 * 掲載中の店・現場・QR・今効く売り手の版を置き、QR のトークンを返す（G-01 が 200 で開く形）。
 */
function sessionStorageQrToken(): string
{
    $kitchen = Kitchen::factory()->create([
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    MenuItem::factory()->create(['kitchen_id' => $kitchen->id]);
    $site = Site::factory()->create();
    $token = Tokens::generate();
    SiteQr::factory()->create([
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'token_hash' => app(Tokens::class)->hash($token),
    ]);
    Seller::factory()->create(['valid_from' => now()->subDay()]);

    return $token;
}

it('SESSION_ENCRYPT を書かなければ、セッションは暗号にする', function (): void {
    // .env と phpunit.xml の値に頼らず、env に無いときの config/session.php の既定を見る
    $server = $_SERVER['SESSION_ENCRYPT'] ?? null;
    $env = $_ENV['SESSION_ENCRYPT'] ?? null;
    $putenv = getenv('SESSION_ENCRYPT');
    unset($_SERVER['SESSION_ENCRYPT'], $_ENV['SESSION_ENCRYPT']);
    putenv('SESSION_ENCRYPT');

    try {
        $config = require config_path('session.php');
    } finally {
        if ($server !== null) {
            $_SERVER['SESSION_ENCRYPT'] = $server;
        }
        if ($env !== null) {
            $_ENV['SESSION_ENCRYPT'] = $env;
        }
        if ($putenv !== false) {
            putenv("SESSION_ENCRYPT={$putenv}");
        }
    }

    expect($config['encrypt'])->toBeTrue();
});

it('QR の URL を開いた後、sessions の表の payload にトークンが生で入らない', function (): void {
    $token = sessionStorageQrToken();

    $response = $this->get('/g/'.$token)->assertOk();
    $sessionId = (string) $response->getCookie(config()->string('session.cookie'))?->getValue();

    // base64 を解いた中身は暗号の包み（さらに base64 の JSON）で、トークンも、トークンを含む URL も持たない
    $payload = (string) DB::table('sessions')->where('id', $sessionId)->value('payload');
    $decoded = base64_decode($payload);
    expect(json_decode(base64_decode($decoded), true))->toHaveKeys(['iv', 'value', 'mac'])
        ->and($decoded)->not->toContain($token)
        ->and($decoded)->not->toContain(url('/g/'.$token));

    // 暗号を解くと、StartSession が書いた URL がある（表を見る場所が正しい）
    expect(sessionPayload($sessionId))->toHaveKey('_previous.url', url('/g/'.$token));
});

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
    expect(sessionPayload($sessionId))->toHaveKey(Auth::guard($guard)->getName(), $user->id);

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
