<?php

declare(strict_types=1);

namespace App\Support\Session;

use App\Support\Database\UnscopedAccess;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Session\DatabaseSessionHandler;

/**
 * sessions の表に、誰か（user_id）・IP（ip_address）・ブラウザ（user_agent）を書かない handler（設計書 §10-5・D-30・U-78）。
 * 3 つの列は NULL のまま。中身（payload）と最後に使った時刻だけを書く。
 * driver の名前は database のまま使う（本番の設定の確かめ ProductionEnvCheck が database を見る）。
 */
#[UnscopedAccess(reason: 'セッションの表（sessions）を読み書きする接続を作る。店の持ち物ではない。')]
final class NoTrackingDatabaseSessionHandler extends DatabaseSessionHandler
{
    /**
     * config/session.php の接続・表・時間で作る（Laravel の database の driver と同じ値）。
     */
    public static function fromConfig(Application $app): self
    {
        $connection = config('session.connection');

        return new self(
            $app->make('db')->connection(is_string($connection) ? $connection : null),
            config()->string('session.table'),
            config()->integer('session.lifetime'),
            $app,
        );
    }

    /**
     * user_id を書かない。
     *
     * @param  array<string, mixed>  $payload
     * @return $this
     */
    protected function addUserInformation(&$payload): static
    {
        return $this;
    }

    /**
     * ip_address と user_agent を書かない。
     *
     * @param  array<string, mixed>  $payload
     * @return $this
     */
    protected function addRequestInformation(&$payload): static
    {
        return $this;
    }
}
