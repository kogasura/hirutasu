<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * アプリを起こした直後に、テストの DB 名を確かめる。
     * setUp の中で RefreshDatabase などのトレイトが動くより前に呼ばれるので、
     * ここで止めれば、手元や本番の DB を消すことはない。
     * config の値ではなく、DB_URL を読み込んだ後の実際につなぐ DB 名で確かめる
     * （DB_URL があると、Laravel はそちらの DB 名でつなぐため）。
     * この時点では PDO はまだつながないので、DB には触らない。
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        /** @var DatabaseManager $db */
        $db = $app->make('db');

        self::ensureTestDatabase($db->connection()->getDatabaseName());

        return $app;
    }

    /**
     * テストの DB 名が `_test` で終わらなければ例外で止める。
     */
    public static function ensureTestDatabase(mixed $database): void
    {
        if (is_string($database) && str_ends_with($database, '_test')) {
            return;
        }

        $shown = is_string($database) ? $database : get_debug_type($database);

        throw new RuntimeException(
            "テストの DB 名が _test で終わっていません（{$shown}）。手元や本番の DB を消さないように止めました。"
            .' phpunit.xml の DB_DATABASE と、DB_URL が入っていないか、config:cache が残っていないかを確かめてください。'
        );
    }
}
