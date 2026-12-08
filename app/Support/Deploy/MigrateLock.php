<?php

declare(strict_types=1);

namespace App\Support\Deploy;

use App\Support\Database\UnscopedAccess;
use Illuminate\Database\Connection;
use Throwable;

/**
 * デプロイの migrate（hirutasu:migrate）を二重に流さないための、MySQL の名前付きロック（GET_LOCK）。
 * ロックは接続に付くので、PHP が死ねば MySQL がすぐ外す。DDL では外れない。
 */
#[UnscopedAccess(reason: 'デプロイの migrate を二重に流さないため、MySQL の名前付きロックを取る・離す。表の行は読まない（§9-4 の 7）')]
final class MigrateLock
{
    /**
     * ロックの名前。名前付きロックは MySQL のサーバー全体で 1 つの名前空間（64 字まで）なので、DB の名前から作る
     * （共有の MySQL でほかの DB と取り合わないため）。
     */
    public static function name(Connection $connection): string
    {
        return 'hirutasu-migrate:'.substr(hash('sha256', $connection->getDatabaseName()), 0, 40);
    }

    /**
     * 待たずに（0 秒）取る。true は取れた・false はほかの接続が持っている・null は MySQL の側の誤り（GET_LOCK が NULL）。
     */
    public static function acquire(Connection $connection): ?bool
    {
        $got = $connection->scalar('SELECT GET_LOCK(?, 0)', [self::name($connection)]);

        return $got === null ? null : $got === 1 || $got === '1';
    }

    /**
     * 離す。接続が切れていればロックはもう外れているので、落ちても投げない（migrate の結果を上書きしない）。
     */
    public static function release(Connection $connection): void
    {
        try {
            $connection->scalar('SELECT RELEASE_LOCK(?)', [self::name($connection)]);
        } catch (Throwable) {
            // 接続が切れていれば、ロックはもう外れている
        }
    }
}
