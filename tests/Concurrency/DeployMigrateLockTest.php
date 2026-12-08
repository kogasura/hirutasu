<?php

declare(strict_types=1);

use App\Console\Commands\DeployMigrate;
use App\Support\Deploy\MigrateLock;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Support\SecondConnection;
use Tests\TestCase;

// SchemaLockSmokeTest と同じ形（uses・afterEach）で片付ける（設計書 §16-4）。
uses(TestCase::class, DatabaseTruncation::class);

/*
| デプロイの migrate（hirutasu:migrate）は、MySQL の名前付きロックを持って流す。
| 前の migrate（切られた SSH の向こうでまだ動いている物）がロックを持つ間は、migrate を呼ばずに 88 を返す。
*/

afterEach(function (): void {
    SecondConnection::close();

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    $this->truncateTablesForAllConnections();
});

it('2 本目の接続が同じ名前のロックを持つ間は、migrate を呼ばずに 88 を返し、離せば migrate を流してロックを離す', function (): void {
    $second = SecondConnection::open();
    $name = MigrateLock::name(DB::connection());
    expect((int) $second->scalar('SELECT GET_LOCK(?, 0)', [$name]))->toBe(1);

    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        if ($query->connectionName === DB::getDefaultConnection()) {
            $sql[] = $query->sql;
        }
    });

    $this->artisan('hirutasu:migrate')->assertExitCode(DeployMigrate::LOCKED)->run();
    expect($sql)->toBe(['SELECT GET_LOCK(?, 0)']);

    $second->scalar('SELECT RELEASE_LOCK(?)', [$name]);
    $sql = [];

    $this->artisan('hirutasu:migrate')->assertExitCode(0)->run();
    expect(implode("\n", $sql))->toContain('migrations')
        ->and((int) $second->scalar('SELECT GET_LOCK(?, 0)', [$name]))->toBe(1);
});
