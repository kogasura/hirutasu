<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProductionConfig;

afterEach(function (): void {
    // boot が残す静的な旗を元に戻す（アプリはテストのたびに作り直される）
    DB::prohibitDestructiveCommands(false);
});

it('テストの env では、設定が足りなくても boot で止まらない', function (): void {
    config(['app.debug' => true, 'hirutasu.launched' => null]);

    (new AppServiceProvider($this->app))->boot();

    expect($this->app->isProduction())->toBeFalse();
});

it('本番で設定が足りなければ、boot で RuntimeException になる', function (): void {
    config(ProductionConfig::ready());
    config(['session.secure' => null, 'hirutasu.launched' => null]);
    $this->app['env'] = 'production';

    expect(fn () => (new AppServiceProvider($this->app))->boot())
        ->toThrow(RuntimeException::class, '本番の設定が足りないので起動を止めました（2 件）');
});

it('.env の無い所の package:discover では、production の扱いでも boot で止まらない', function (): void {
    // .env が無いと env は config/app.php の既定の production になる。composer install の後に流れる
    config(['app.debug' => true, 'hirutasu.launched' => null]);
    $this->app['env'] = 'production';
    $argvBefore = $_SERVER['argv'];
    $_SERVER['argv'] = ['artisan', 'package:discover', '--ansi'];

    try {
        (new AppServiceProvider($this->app))->boot();
    } finally {
        $_SERVER['argv'] = $argvBefore;
    }

    expect($this->app->isProduction())->toBeTrue();
});

it('production の扱いで、飛ばす一覧に無いコマンド（migrate）なら boot で止まる', function (): void {
    config(['app.debug' => true]);
    $this->app['env'] = 'production';
    $argvBefore = $_SERVER['argv'];
    $_SERVER['argv'] = ['artisan', 'migrate', '--force'];

    try {
        expect(fn () => (new AppServiceProvider($this->app))->boot())
            ->toThrow(RuntimeException::class, '本番の設定が足りないので起動を止めました');
    } finally {
        $_SERVER['argv'] = $argvBefore;
    }
});

it('production の扱いでも、立て直しのコマンドでは boot で止まらない', function (string $command): void {
    config(['app.debug' => true, 'hirutasu.launched' => null]);
    $this->app['env'] = 'production';
    $argvBefore = $_SERVER['argv'];
    $_SERVER['argv'] = ['artisan', $command];

    try {
        (new AppServiceProvider($this->app))->boot();
    } finally {
        $_SERVER['argv'] = $argvBefore;
    }

    expect($this->app->isProduction())->toBeTrue();
})->with(['up', 'down', 'config:clear', 'config:cache', 'cache:clear', 'optimize:clear', 'about']);

it('本番で止めるときは、デバッグ画面を出さないように app.debug を切る', function (): void {
    config(ProductionConfig::ready());
    config(['app.debug' => true]);
    $this->app['env'] = 'production';

    expect(fn () => (new AppServiceProvider($this->app))->boot())
        ->toThrow(RuntimeException::class, 'APP_DEBUG');
    expect(config('app.debug'))->toBeFalse();
});

it('公開の前の本番で Stripe の 3 つがまだ空でも、migrate で boot が止まらない（鍵を書く前のデプロイ）', function (): void {
    config(ProductionConfig::ready());
    config([
        'hirutasu.launched' => false,
        'services.stripe.secret' => null,
        'services.stripe.webhook_secret' => null,
        'services.stripe.account_id' => null,
    ]);
    $this->app['env'] = 'production';
    $argvBefore = $_SERVER['argv'];
    $_SERVER['argv'] = ['artisan', 'migrate', '--force'];

    try {
        (new AppServiceProvider($this->app))->boot();
    } finally {
        $_SERVER['argv'] = $argvBefore;
    }

    expect($this->app->isProduction())->toBeTrue();
});
