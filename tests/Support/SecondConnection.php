<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * 同時実行のテスト（tests/Concurrency・設計書 §14-4）の 2 本目の接続。
 * 既定の接続と同じ設定（同じテストの DB・UTC・READ COMMITTED）で、別の PDO を開く。
 * 使い方: 2 本目でお弁当の日の行を FOR SHARE で握り、1 本目（アプリが使う既定の接続）の待ちを shortenLockWait で短くして、
 * 1 本目の作成・PAID が 1205（ロック待ちの切れ）になるかを見る。
 * 行は確定させないと 2 本目から見えないので、このテストは RefreshDatabase でなく DatabaseTruncation で片付ける。
 */
final class SecondConnection
{
    /** 2 本目の接続の名前（config の database.connections に足す） */
    public const string NAME = 'concurrency_second';

    /**
     * 2 本目の接続を開く。テストの DB（名前が _test で終わる）でなければ止める。
     * 既定の接続が tx の中（RefreshDatabase を付けた試験など）なら止める。確定していない行は 2 本目から見えず、
     * ロックの試験が何も握らないまま通ってしまうため。2 本目は、既定の接続で tx を始める前に開く。
     */
    public static function open(): Connection
    {
        if (DB::connection()->transactionLevel() > 0) {
            throw new LogicException('2 本目の接続は、既定の接続が tx の外のときに開きます（RefreshDatabase でなく DatabaseTruncation を使う）。');
        }

        $default = config('database.default');
        assert(is_string($default));

        config(['database.connections.'.self::NAME => config('database.connections.'.$default)]);
        DB::purge(self::NAME);

        $connection = DB::connection(self::NAME);
        TestCase::ensureTestDatabase($connection->getDatabaseName());

        return $connection;
    }

    /**
     * 2 本目の接続を閉じる（開いた tx は MySQL が戻す）。開いていなくても落ちない。
     * 次のテストの TRUNCATE が、握られたままのロックで待たないよう、各テストの後に呼ぶ。
     */
    public static function close(): void
    {
        DB::purge(self::NAME);
    }

    /**
     * その接続のロック待ちを短くする（既定は 50 秒）。待ちが切れると 1205 の QueryException になる。
     */
    public static function shortenLockWait(ConnectionInterface $connection, int $seconds = 1): void
    {
        $connection->statement('SET SESSION innodb_lock_wait_timeout = '.$seconds);
    }
}
