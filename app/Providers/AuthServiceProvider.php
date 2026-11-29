<?php

declare(strict_types=1);

namespace App\Providers;

use App\Auth\ActiveEloquentUserProvider;
use App\Support\Session\NoTrackingDatabaseSessionHandler;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * ログインの守り（設計書 §6-1 O-7・§11-4 の 9・§11-5 の 5・§10-5）。
 * - provider の active_eloquent: 止めたログイン・消したログインを引かない（config/auth.php の providers）。
 * - セッションの database: sessions に user_id・ip_address・user_agent を書かない。
 */
final class AuthServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Auth の facade は使わない（guard を名指ししない Auth:: を app の中に置かない・DefaultGuardTest）
        $this->app->make(AuthManager::class)->provider('active_eloquent', function (Application $app, array $config): ActiveEloquentUserProvider {
            $model = $config['model'] ?? null;

            if (! is_string($model) || $model === '') {
                throw new RuntimeException('active_eloquent の provider には model が要ります。');
            }

            return new ActiveEloquentUserProvider($app->make('hash'), $model);
        });

        // Laravel の database の driver を、同じ名前のまま差し替える
        Session::extend('database', fn (Application $app): NoTrackingDatabaseSessionHandler => NoTrackingDatabaseSessionHandler::fromConfig($app));
    }
}
