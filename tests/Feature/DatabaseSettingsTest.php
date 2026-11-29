<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\Migrations\RefreshCommand;
use Illuminate\Database\Console\Migrations\ResetCommand;
use Illuminate\Database\Console\Migrations\RollbackCommand;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProductionConfig;

/**
 * 止める仕組み（Prohibitable）が持つ静的な旗を読む。
 */
function destructiveCommandIsProhibited(string $command): bool
{
    $property = new ReflectionProperty($command, 'prohibitedFromRunning');

    return (bool) $property->getValue();
}

afterEach(function (): void {
    // 静的な旗が次のテストに残らないように戻す
    DB::prohibitDestructiveCommands(false);
});

it('テストは MySQL の hirutasu_test で走る', function (): void {
    expect(DB::connection()->getDriverName())->toBe('mysql');
    expect(DB::scalar('SELECT DATABASE()'))->toBe('hirutasu_test');
});

it('DB_URL で _test でない DB を指すと、アプリを起こした所で止まる', function (): void {
    // DB_URL があると、Laravel は DB_DATABASE ではなく URL の DB 名でつなぐ
    $before = $_SERVER['DB_URL'] ?? null;
    $_SERVER['DB_URL'] = 'mysql://hirutasu:hirutasu@db:3306/hirutasu';

    try {
        expect(fn () => $this->createApplication())
            ->toThrow(RuntimeException::class, 'テストの DB 名が _test で終わっていません（hirutasu）');
    } finally {
        if ($before === null) {
            unset($_SERVER['DB_URL']);
        } else {
            $_SERVER['DB_URL'] = $before;
        }
    }
});

it('接続のタイムゾーンは +00:00 で、サーバーの既定が +09:00 でも UTC で動く', function (): void {
    // compose.yaml の db は本番に合わせて既定を +09:00 にしている。違いがあるときに確かめる
    expect(DB::scalar('SELECT @@global.time_zone'))->toBe('+09:00');
    expect(DB::scalar('SELECT @@session.time_zone'))->toBe('+00:00');

    // DB の NOW() と PHP の UTC の今が、ほぼ同じ（9 時間ずれていない）
    $diff = DB::scalar('SELECT TIMESTAMPDIFF(SECOND, NOW(), ?)', [gmdate('Y-m-d H:i:s')]);
    expect(abs((int) $diff))->toBeLessThan(60);
});

it('接続の分離は READ-COMMITTED', function (): void {
    expect(DB::scalar('SELECT @@session.transaction_isolation'))->toBe('READ-COMMITTED');
});

it('アプリのタイムゾーンは UTC', function (): void {
    expect(config('app.timezone'))->toBe('UTC');
    expect(date_default_timezone_get())->toBe('UTC');
});

it('本番でないときは DB を消すコマンドを止めない', function (): void {
    expect(app()->isProduction())->toBeFalse();

    foreach ([WipeCommand::class, FreshCommand::class, ResetCommand::class, RefreshCommand::class, RollbackCommand::class] as $command) {
        expect(destructiveCommandIsProhibited($command))->toBeFalse();
    }
});

it('本番では :command が止まる', function (string $command): void {
    // アプリを本番の扱いにして、AppServiceProvider の boot をもう一度流す
    // （本番の起動の確かめを通るように、本番の設定をそろえておく）
    config(ProductionConfig::ready());
    app()->instance('env', 'production');
    (new AppServiceProvider(app()))->boot();

    // --force を付けない。止める仕組みが壊れていても、本番の確認の問いで止まり、DB は消えない
    $this->artisan($command)
        ->expectsOutputToContain('This command is prohibited from running in this environment.')
        ->assertFailed();
})->with(['db:wipe', 'migrate:fresh', 'migrate:reset', 'migrate:refresh', 'migrate:rollback']);
