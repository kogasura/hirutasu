<?php

declare(strict_types=1);

use App\Support\ProductionEnvCheck;
use Illuminate\Config\Repository;
use Tests\Support\ProductionConfig;

// 本番の起動の確かめを、config の値だけで確かめる。アプリも DB も起こさない。

/** 公開の後の正しい前提（live の鍵）。 */
const PRODUCTION_ENV_LAUNCHED_LIVE = ['hirutasu.launched' => true, 'services.stripe.secret' => 'rk_live_not_a_real_key'];

/**
 * 本番の正しい値に、$overrides を上書きした config を作る。
 *
 * @param  array<string, mixed>  $overrides
 */
function productionConfig(array $overrides = []): Repository
{
    $config = new Repository;
    $config->set(array_merge(ProductionConfig::ready(), $overrides));

    return $config;
}

it(':dataset なら問題は無い', function (array $overrides): void {
    expect(ProductionEnvCheck::problems(productionConfig($overrides)))->toBe([]);
})->with([
    '本番の正しい値' => [[]],
    '公開の前で、Stripe の 3 つが全部空（鍵を書く前の本番）' => [[
        'services.stripe.secret' => null,
        'services.stripe.webhook_secret' => null,
        'services.stripe.account_id' => null,
    ]],
]);

it(':dataset なら、その 1 件だけが問題に出る', function (array $overrides, string $name): void {
    $problems = ProductionEnvCheck::problems(productionConfig($overrides));

    expect($problems)->toHaveCount(1);
    expect($problems[0])->toContain($name);
})->with([
    'APP_DEBUG が true' => [['app.debug' => true], 'APP_DEBUG'],
    'APP_KEY が空' => [['app.key' => ''], 'APP_KEY'],
    'APP_URL が http' => [['app.url' => 'http://hirutasu.example.jp'], 'APP_URL'],
    'PII_ENCRYPTION_KEY が無い' => [['hirutasu.pii.encryption_key' => null], 'PII_ENCRYPTION_KEY'],
    'PII の鍵が 2 つ同じ' => [['hirutasu.pii.index_key' => base64_encode(str_repeat('a', 32))], 'PII_INDEX_KEY'],
    'SESSION_SECURE_COOKIE が false' => [['session.secure' => false], 'SESSION_SECURE_COOKIE'],
    'SESSION_SAME_SITE が none' => [['session.same_site' => 'none'], 'SESSION_SAME_SITE'],
    'SESSION_ENCRYPT が false' => [['session.encrypt' => false], 'SESSION_ENCRYPT'],
    'HIRUTASU_LAUNCHED が文字列' => [['hirutasu.launched' => 'yes'], 'HIRUTASU_LAUNCHED'],
    '公開の前で、STRIPE_SECRET が live の鍵' => [['services.stripe.secret' => 'rk_live_not_a_real_key'], 'STRIPE_SECRET'],
    '公開の後で、STRIPE_SECRET が test の鍵' => [['hirutasu.launched' => true], 'STRIPE_SECRET'],
    '公開の後で、STRIPE_WEBHOOK_SECRET の頭が違う' => [[...PRODUCTION_ENV_LAUNCHED_LIVE, 'services.stripe.webhook_secret' => 'rk_live_x'], 'STRIPE_WEBHOOK_SECRET'],
]);

it('鍵の形の問題の文は、そのときに受ける頭を全部出す（:dataset）', function (bool $launched, string $secret, string $shown): void {
    $problems = ProductionEnvCheck::problems(productionConfig([
        'hirutasu.launched' => $launched,
        'services.stripe.secret' => $secret,
    ]));

    expect($problems)->toBe(["STRIPE_SECRET の形が違います（{$shown} で始まる値にしてください）。"]);
})->with([
    '公開の後は rk_live_ か sk_live_' => [true, 'sk_test_not_a_real_key', 'rk_live_ か sk_live_'],
]);

it('公開の後は制限なしの live の鍵（sk_live_）も受ける（ユーザーの決定・D-48）', function (): void {
    expect(ProductionEnvCheck::problems(productionConfig([...PRODUCTION_ENV_LAUNCHED_LIVE, 'services.stripe.secret' => 'sk_live_not_a_real_key'])))->toBe([]);
});

it('公開の後で Stripe の 3 つが全部空なら、3 つとも問題に出る', function (): void {
    $problems = ProductionEnvCheck::problems(productionConfig([
        'hirutasu.launched' => true,
        'services.stripe.secret' => null,
        'services.stripe.webhook_secret' => null,
        'services.stripe.account_id' => null,
    ]));

    expect($problems)->toHaveCount(3)
        ->and($problems[0])->toContain('STRIPE_SECRET')
        ->and($problems[1])->toContain('STRIPE_WEBHOOK_SECRET')
        ->and($problems[2])->toContain('STRIPE_ACCOUNT_ID');
});

it('HIRUTASU_LAUNCHED が true か false でなければ、Stripe は公開の前として見る（空でも Stripe の問題は出ない）', function (): void {
    $problems = ProductionEnvCheck::problems(productionConfig([
        'hirutasu.launched' => 'yes',
        'services.stripe.secret' => null,
        'services.stripe.webhook_secret' => null,
        'services.stripe.account_id' => null,
    ]));

    expect($problems)->toHaveCount(1)
        ->and($problems[0])->toContain('HIRUTASU_LAUNCHED');
});

it('Stripe の問題の文に、鍵・秘密・アカウントの値が入らない', function (): void {
    $secret = 'sk_live_'.bin2hex(random_bytes(8));
    $webhookSecret = 'whsec '.bin2hex(random_bytes(8));
    $accountId = 'acct '.bin2hex(random_bytes(8));

    $problems = ProductionEnvCheck::problems(productionConfig([
        'services.stripe.secret' => $secret,
        'services.stripe.webhook_secret' => $webhookSecret,
        'services.stripe.account_id' => $accountId,
    ]));

    expect($problems)->toHaveCount(3);
    $message = implode(PHP_EOL, $problems);
    foreach ([$secret, $webhookSecret, $accountId] as $value) {
        expect($message)->not->toContain($value);
    }
    foreach ([substr($secret, 8), substr($webhookSecret, 6), substr($accountId, 5)] as $tail) {
        expect($message)->not->toContain($tail);
    }
});

it('問題が 2 つ以上あれば、assertReady の例外 1 回に全部が入る', function (): void {
    $config = productionConfig([
        'app.debug' => true,
        'session.secure' => null,
        'hirutasu.launched' => null,
    ]);

    try {
        ProductionEnvCheck::assertReady($config);
        $this->fail('RuntimeException が投げられませんでした');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('3 件');
        expect($e->getMessage())->toContain('APP_DEBUG');
        expect($e->getMessage())->toContain('SESSION_SECURE_COOKIE');
        expect($e->getMessage())->toContain('HIRUTASU_LAUNCHED');
    }
});

it('例外のメッセージに、鍵・APP_KEY・URL の値が入らない', function (): void {
    $appKey = 'base64:'.base64_encode(random_bytes(32));
    $badPiiKey = base64_encode(random_bytes(16));
    $indexKey = base64_encode(random_bytes(32));
    $url = 'http://secret-host.example.jp';
    $domain = 'secret-domain.example.jp';
    $cookie = 'secret_cookie_name';
    $resendKey = 'secret-resend-key-'.bin2hex(random_bytes(8));
    $alertEmail = 'secret-alert-address';

    $config = productionConfig([
        'app.key' => $appKey,
        'app.url' => $url,
        'hirutasu.pii.encryption_key' => $badPiiKey,
        'hirutasu.pii.index_key' => $indexKey,
        'session.domain' => $domain,
        'session.cookie' => $cookie,
        'mail.default' => 'log',
        'services.resend.key' => $resendKey,
        'hirutasu.alert_email' => $alertEmail,
    ]);

    try {
        ProductionEnvCheck::assertReady($config);
        $this->fail('RuntimeException が投げられませんでした');
    } catch (RuntimeException $e) {
        $message = $e->getMessage();

        expect($message)->toContain('APP_URL');
        expect($message)->toContain('PII_ENCRYPTION_KEY');
        expect($message)->toContain('SESSION_DOMAIN');
        expect($message)->toContain('SESSION_COOKIE');
        expect($message)->toContain('MAIL_MAILER');
        expect($message)->toContain('ALERT_EMAIL');
        foreach ([$appKey, $badPiiKey, $indexKey, $url, 'secret-host', $domain, $cookie, $resendKey, $alertEmail] as $secret) {
            expect($message)->not->toContain($secret);
        }
    }
});
