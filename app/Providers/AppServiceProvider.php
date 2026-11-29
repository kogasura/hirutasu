<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Crypto\PiiCrypto;
use App\Support\Crypto\PiiKeys;
use App\Support\Crypto\Tokens;
use App\Support\Kitchen\KitchenContextInJobs;
use App\Support\Mail\ResendClientFactory;
use App\Support\ProductionEnvCheck;
use App\Support\RateLimits;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * 本番でも、設定の確かめを飛ばす artisan のコマンド。
     * package:discover は .env の無い所（composer install の後）で流れる。
     * 残りは、.env を直した後に立て直すためのコマンド（止めたままだとメンテから戻せない）。
     * migrate などの業務のコマンドは入れない（設定が足りなければ止める）。
     */
    private const array UNCHECKED_COMMANDS = [
        'package:discover',
        'up',
        'down',
        'config:clear',
        'config:cache',
        'cache:clear',
        'optimize:clear',
        'about',
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // 使うときに初めて作る。鍵の無い手元でも、使うまでは落ちない。
        $this->app->singleton(PiiKeys::class, fn (Application $app): PiiKeys => PiiKeys::fromConfig($app->make('config')));
        $this->app->singleton(PiiCrypto::class);
        $this->app->singleton(Tokens::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 本番だけ、設定がそろっていなければ起動を止める（手元とテストでは見ない）。
        // 飛ばすコマンドは UNCHECKED_COMMANDS。
        if ($this->app->isProduction() && ! $this->app->runningConsoleCommand(self::UNCHECKED_COMMANDS)) {
            try {
                ProductionEnvCheck::assertReady($this->app->make('config'));
            } catch (RuntimeException $e) {
                // APP_DEBUG=true のまま止めると、全部の要求にデバッグ画面（中の作り）が出る。止める前に切る。
                $this->app->make('config')->set('app.debug', false);

                throw $e;
            }
        }

        // 本番では DB を消す・巻き戻すコマンドを止める
        // （db:wipe・migrate:fresh・migrate:refresh・migrate:reset・migrate:rollback）。
        DB::prohibitDestructiveCommands($this->app->isProduction());

        // 埋められない属性を fill に渡したら、黙って捨てずに例外にする（本番でも・設計書 §11-2 の 7）。
        Model::preventSilentlyDiscardingAttributes();

        RateLimits::define();

        // ジョブは店の文脈の無い状態から始める（sync の接続と dispatchSync でも）。
        KitchenContextInJobs::register($this->app, $this->app->make(Dispatcher::class));

        // Resend の送り手を、打ち切りの時間を付けた client で作り直す（ResendClientFactory）。
        Mail::extend('resend', function (array $config): ResendTransport {
            $key = $config['key'] ?? config('services.resend.key');

            return new ResendTransport(ResendClientFactory::make(is_string($key) ? $key : ''));
        });
    }
}
