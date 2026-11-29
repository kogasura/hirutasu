<?php

declare(strict_types=1);

use App\Support\Heartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'hirutasu.heartbeats' => ['queue-work' => 5, 'cutoff' => 30],
        'hirutasu.revision' => 'abc1234',
        'hirutasu.launched' => false,
    ]);
});

/**
 * 全部の心拍を今の時刻で打つ。
 */
function beatAllHeartbeats(): void
{
    app(Heartbeat::class)->beat('queue-work');
    app(Heartbeat::class)->beat('cutoff');
}

it('心拍が全部新しければ 200 で ok を返す', function (): void {
    beatAllHeartbeats();

    $this->get('/health')
        ->assertStatus(200)
        ->assertExactJson(['status' => 'ok', 'revision' => 'abc1234', 'launched' => false]);
});

it('launched は config が true のときだけ true', function (mixed $launched, bool $expected): void {
    config(['hirutasu.launched' => $launched]);
    beatAllHeartbeats();

    $this->get('/health')
        ->assertStatus(200)
        ->assertJsonPath('launched', $expected);
})->with([
    'true' => [true, true],
    '未設定' => [null, false],
    '文字列の true' => ['true', false],
]);

it('revision が無ければ null を返す', function (): void {
    config(['hirutasu.revision' => null]);
    beatAllHeartbeats();

    $this->get('/health')
        ->assertStatus(200)
        ->assertExactJson(['status' => 'ok', 'revision' => null, 'launched' => false]);
});

it('古い心拍が 1 つでもあれば 503 で stale を返し、どれが古いかは返さない', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-29 03:00:00', 'UTC'));
    beatAllHeartbeats();
    $this->travelTo(CarbonImmutable::parse('2026-11-29 03:06:00', 'UTC'));

    $response = $this->get('/health')
        ->assertStatus(503)
        ->assertExactJson(['status' => 'stale', 'revision' => 'abc1234', 'launched' => false]);

    expect($response->getContent())->not->toContain('queue-work');
});

it('心拍の行が無ければ 503 で stale を返す', function (): void {
    $this->get('/health')
        ->assertStatus(503)
        ->assertExactJson(['status' => 'stale', 'revision' => 'abc1234', 'launched' => false]);
});

it('DB に繋げなければ 503 で down を返す', function (): void {
    $mysql = config('database.connections.mysql');
    assert(is_array($mysql));
    // 繋がらない口（ポート 1）を既定の接続にする
    config([
        'database.connections.unreachable' => ['host' => '127.0.0.1', 'port' => 1] + $mysql,
        'database.default' => 'unreachable',
    ]);

    try {
        $this->get('/health')
            ->assertStatus(503)
            ->assertExactJson(['status' => 'down', 'revision' => 'abc1234', 'launched' => false]);
    } finally {
        // RefreshDatabase が後で既定の接続を戻すので、元に戻す
        config(['database.default' => 'mysql']);
        DB::purge('unreachable');
    }
});

it('返事にクッキー（セッション・XSRF）が付かない', function (): void {
    beatAllHeartbeats();

    // 比べの的: web の組の route（トップ）にはセッションと XSRF のクッキーが付く
    $names = collect($this->get('/')->headers->getCookies())->map(fn ($cookie) => $cookie->getName())->all();
    expect($names)->toContain('XSRF-TOKEN', config('session.cookie'));

    $response = $this->get('/health')->assertStatus(200);

    expect($response->headers->getCookies())->toBe([])
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();
});

it('Laravel の既定の /up は無い（404）', function (): void {
    $this->get('/up')->assertStatus(404);
});

describe('REVISION のファイル', function (): void {
    beforeEach(function (): void {
        $this->revisionPath = base_path('REVISION');
        $this->ownsRevision = false;

        // 前のテストが途中で止まった残りかもしれない。黙って飛ばさず、消すように言って落とす
        if (file_exists($this->revisionPath)) {
            $this->fail('REVISION のファイルが残っています。テストの残りなら消してから流してください: '.$this->revisionPath);
        }

        $this->ownsRevision = true;
    });

    afterEach(function (): void {
        // テストが作った物だけを消す（前からあった物は消さない）
        clearstatcache();

        if ($this->ownsRevision && file_exists($this->revisionPath)) {
            unlink($this->revisionPath);
        }
    });

    /**
     * config/hirutasu.php を読み直して revision を取る。
     */
    $readRevision = function (): mixed {
        $config = require config_path('hirutasu.php');

        return $config['revision'];
    };

    it('あれば、中身の前後の空白と改行を取った物を返す', function () use ($readRevision): void {
        file_put_contents($this->revisionPath, "  1a2b3c4\n");

        expect($readRevision())->toBe('1a2b3c4');
    });

    it('無ければ null を返す', function () use ($readRevision): void {
        expect($readRevision())->toBeNull();
    });

    it('空なら null を返す', function () use ($readRevision): void {
        file_put_contents($this->revisionPath, "\n");

        expect($readRevision())->toBeNull();
    });
});
