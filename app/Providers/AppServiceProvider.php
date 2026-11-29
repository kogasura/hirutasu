<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 本番では DB を消す・巻き戻すコマンドを止める
        // （db:wipe・migrate:fresh・migrate:refresh・migrate:reset・migrate:rollback）。
        DB::prohibitDestructiveCommands($this->app->isProduction());
    }
}
