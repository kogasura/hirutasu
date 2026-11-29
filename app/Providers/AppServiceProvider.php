<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Crypto\PiiCrypto;
use App\Support\Crypto\PiiKeys;
use App\Support\Crypto\Tokens;
use App\Support\ProductionEnvCheck;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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

        $this->defineRateLimits();
    }

    /**
     * レート制限の名前を決める（route に throttle:<名前> で付ける）。
     * 回数は config/hirutasu.php の rate_limits。超えたら 429。
     * トークンは route の引数 {token} から取り、Tokens::hash の HMAC にしてから数える。
     */
    private function defineRateLimits(): void
    {
        // QR トークンごと（menu・create）
        RateLimiter::for('guest_qr', fn (Request $request): Limit => Limit::perMinute($this->rateLimit('guest_qr'))
            ->by($this->tokenKey($request)));

        // 完了画面のトークンごと（status・cancel）
        RateLimiter::for('guest_order', fn (Request $request): Limit => Limit::perMinute($this->rateLimit('guest_order'))
            ->by($this->tokenKey($request)));

        // ログインしていない要求の IP ごと。ログインした要求は数えない（user が数える）
        RateLimiter::for('anon_ip', fn (Request $request): Limit|Unlimited => $request->user() !== null
            ? Limit::none()
            : Limit::perMinute($this->rateLimit('anon_ip'))->by((string) $request->ip()));

        // ログインした要求のユーザーごと。ログインしていない要求は数えない（anon_ip が数える）
        // M1 で guard（kitchen・operator）を足したら、guard ごとに分けて数える形に直す
        RateLimiter::for('user', fn (Request $request): Limit|Unlimited => $request->user() === null
            ? Limit::none()
            : Limit::perMinute($this->rateLimit('user'))->by($this->userKey($request)));

        // 写真の配信の IP ごと
        RateLimiter::for('menu_image_ip', fn (Request $request): Limit => Limit::perMinute($this->rateLimit('menu_image_ip'))
            ->by((string) $request->ip()));

        // 写真 1 枚（publicKey）ごと
        RateLimiter::for('menu_image_key', fn (Request $request): Limit => Limit::perMinute($this->rateLimit('menu_image_key'))
            ->by($this->tokenKey($request)));

        // 写真の配信の全体で 1 つ（キーは名前だけ）
        RateLimiter::for('menu_image_global', fn (): Limit => Limit::perMinute($this->rateLimit('menu_image_global')));
    }

    /**
     * 1 分あたりの回数。要求のたびに config から読む。
     */
    private function rateLimit(string $name): int
    {
        return $this->app->make('config')->integer("hirutasu.rate_limits.{$name}");
    }

    /**
     * route の引数 {token} の HMAC。生のトークンを cache に置かない。
     */
    private function tokenKey(Request $request): string
    {
        $token = $request->route('token');

        if (! is_string($token) || $token === '') {
            throw new RuntimeException('このレート制限には route の引数 {token} が要ります。');
        }

        return $this->app->make(Tokens::class)->hash($token);
    }

    /**
     * ログインした人のキー。違う種類のログイン（モデル）で id が重なっても混ぜない。
     */
    private function userKey(Request $request): string
    {
        $user = $request->user();
        $id = $user?->getAuthIdentifier();

        if ($user === null || ! (is_int($id) || is_string($id))) {
            throw new RuntimeException('ログインした人の id が取れません。');
        }

        return $user::class.'|'.$id;
    }
}
