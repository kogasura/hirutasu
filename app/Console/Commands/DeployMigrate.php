<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Deploy\MigrateLock;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;

/**
 * migrate --force を、MySQL の名前付きロック（MigrateLock）を持って流す（設計書 §9-4 の 7）。
 * デプロイ（scripts/deploy/deploy.sh）が、migrate の最中に SSH を切られた後に流し直すときに、前の migrate がまだ動いていれば
 * 二重に流さないため。ロックが取れなければ migrate を呼ばずに LOCKED を返す。取れたら migrate の終了コードを返す。
 * Laravel の --isolated は使わない（PHP が死ぬと cache_locks の行が 1 時間残り、その間は流し直せない）。
 * ロックは migrate が使う接続（Migrator が引く既定の接続・同じ session）で取る。
 */
final class DeployMigrate extends Command
{
    /** 前の migrate がまだロックを持っているときの終了コード（deploy.sh の MIGRATE_LOCKED_RC と同じ） */
    public const int LOCKED = 88;

    protected $signature = 'hirutasu:migrate';

    protected $description = 'migrate --force を MySQL の名前付きロックを持って流す（前の migrate が動いていれば 88 を返す）';

    public function handle(Migrator $migrator): int
    {
        $connection = $migrator->resolveConnection(null);
        $got = MigrateLock::acquire($connection);

        if ($got === null) {
            $this->error('migrate のロックを取れませんでした（GET_LOCK が NULL を返した）。');

            return self::FAILURE;
        }

        if (! $got) {
            $this->warn('前の migrate がまだ動いています（ロックを持っている）。migrate は流しません。');

            return self::LOCKED;
        }

        try {
            return $this->call('migrate', ['--force' => true]);
        } finally {
            MigrateLock::release($connection);
        }
    }
}
