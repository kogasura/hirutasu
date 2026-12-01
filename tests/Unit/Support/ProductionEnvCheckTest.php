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
    'SESSION_DOMAIN が空文字' => [['session.domain' => '']],
    'LOG_DAILY_DAYS を .env に書いた文字列の 14' => [['logging.channels.daily.max_files' => '14']],
    'HIRUTASU_LAUNCHED が true で、鍵が live' => [PRODUCTION_ENV_LAUNCHED_LIVE],
    '公開の前で、STRIPE_SECRET が空' => [['services.stripe.secret' => '']],
    '公開の前で、STRIPE_WEBHOOK_SECRET が無い' => [['services.stripe.webhook_secret' => null]],
    '公開の前で、STRIPE_ACCOUNT_ID が空' => [['services.stripe.account_id' => '']],
    '公開の前で、STRIPE_SECRET が制限付きの test の鍵' => [['services.stripe.secret' => 'rk_test_not_a_real_key']],
    '公開の前で、STRIPE_SECRET が制限なしの test の鍵（D-48）' => [['services.stripe.secret' => 'sk_test_not_a_real_key']],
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
    'APP_DEBUG が無い' => [['app.debug' => null], 'APP_DEBUG'],
    'APP_KEY が空' => [['app.key' => ''], 'APP_KEY'],
    'APP_KEY が無い' => [['app.key' => null], 'APP_KEY'],
    'APP_URL が http' => [['app.url' => 'http://hirutasu.example.jp'], 'APP_URL'],
    'APP_URL が無い' => [['app.url' => null], 'APP_URL'],
    'PII_ENCRYPTION_KEY が無い' => [['hirutasu.pii.encryption_key' => null], 'PII_ENCRYPTION_KEY'],
    'PII_INDEX_KEY が 16 byte' => [['hirutasu.pii.index_key' => base64_encode(str_repeat('c', 16))], 'PII_INDEX_KEY'],
    'PII の鍵が 2 つ同じ' => [['hirutasu.pii.index_key' => base64_encode(str_repeat('a', 32))], 'PII_INDEX_KEY'],
    'SESSION_DRIVER が file' => [['session.driver' => 'file'], 'SESSION_DRIVER'],
    'SESSION_SECURE_COOKIE が無い' => [['session.secure' => null], 'SESSION_SECURE_COOKIE'],
    'SESSION_SECURE_COOKIE が false' => [['session.secure' => false], 'SESSION_SECURE_COOKIE'],
    'SESSION_COOKIE が既定の名前' => [['session.cookie' => 'hirutasu-session'], 'SESSION_COOKIE'],
    'SESSION_DOMAIN がある' => [['session.domain' => 'hirutasu.example.jp'], 'SESSION_DOMAIN'],
    'SESSION_PATH が / でない' => [['session.path' => '/app'], 'SESSION_PATH'],
    'SESSION_HTTP_ONLY が false' => [['session.http_only' => false], 'SESSION_HTTP_ONLY'],
    'SESSION_SAME_SITE が none' => [['session.same_site' => 'none'], 'SESSION_SAME_SITE'],
    'SESSION_SAME_SITE が strict' => [['session.same_site' => 'strict'], 'SESSION_SAME_SITE'],
    'SESSION_ENCRYPT が false' => [['session.encrypt' => false], 'SESSION_ENCRYPT'],
    'SESSION_ENCRYPT が無い' => [['session.encrypt' => null], 'SESSION_ENCRYPT'],
    'CACHE_STORE が file' => [['cache.default' => 'file'], 'CACHE_STORE'],
    'QUEUE_CONNECTION が sync' => [['queue.default' => 'sync'], 'QUEUE_CONNECTION'],
    'LOG_CHANNEL が stack' => [['logging.default' => 'stack'], 'LOG_CHANNEL'],
    'LOG_DAILY_DAYS が 7' => [['logging.channels.daily.max_files' => 7], 'LOG_DAILY_DAYS'],
    'LOG_DAILY_DAYS が無い' => [['logging.channels.daily.max_files' => null], 'LOG_DAILY_DAYS'],
    'HIRUTASU_LAUNCHED が無い' => [['hirutasu.launched' => null], 'HIRUTASU_LAUNCHED'],
    'HIRUTASU_LAUNCHED が文字列' => [['hirutasu.launched' => 'yes'], 'HIRUTASU_LAUNCHED'],
    'HIRUTASU_LAUNCHED が空文字' => [['hirutasu.launched' => ''], 'HIRUTASU_LAUNCHED'],
    'HIRUTASU_LAUNCHED が 1' => [['hirutasu.launched' => 1], 'HIRUTASU_LAUNCHED'],
    'MAIL_MAILER が log' => [['mail.default' => 'log'], 'MAIL_MAILER'],
    'MAIL_MAILER が無い' => [['mail.default' => null], 'MAIL_MAILER'],
    'RESEND_API_KEY が空' => [['services.resend.key' => ''], 'RESEND_API_KEY'],
    'RESEND_API_KEY が無い' => [['services.resend.key' => null], 'RESEND_API_KEY'],
    'MAIL_FROM_ADDRESS が空' => [['mail.from.address' => ''], 'MAIL_FROM_ADDRESS'],
    'MAIL_FROM_ADDRESS が無い' => [['mail.from.address' => null], 'MAIL_FROM_ADDRESS'],
    'MAIL_FROM_ADDRESS が .env.example のまま' => [['mail.from.address' => 'hello@example.com'], 'MAIL_FROM_ADDRESS'],
    'MAIL_FROM_ADDRESS がメールの形でない' => [['mail.from.address' => 'hirutasu'], 'MAIL_FROM_ADDRESS'],
    'ALERT_EMAIL が例の住所' => [['hirutasu.alert_email' => 'ops@sub.example.jp'], 'ALERT_EMAIL'],
    'OPERATOR_NOTIFY_EMAIL が試験の住所' => [['hirutasu.operator_notify_email' => 'a@shop.test'], 'OPERATOR_NOTIFY_EMAIL'],
    'ALERT_EMAIL が無い' => [['hirutasu.alert_email' => null], 'ALERT_EMAIL'],
    'ALERT_EMAIL が空' => [['hirutasu.alert_email' => ''], 'ALERT_EMAIL'],
    'ALERT_EMAIL がメールの形でない' => [['hirutasu.alert_email' => 'alert.example.jp'], 'ALERT_EMAIL'],
    'OPERATOR_NOTIFY_EMAIL が無い' => [['hirutasu.operator_notify_email' => null], 'OPERATOR_NOTIFY_EMAIL'],
    'OPERATOR_NOTIFY_EMAIL が空' => [['hirutasu.operator_notify_email' => ''], 'OPERATOR_NOTIFY_EMAIL'],
    'OPERATOR_NOTIFY_EMAIL がメールの形でない' => [['hirutasu.operator_notify_email' => 'operator@'], 'OPERATOR_NOTIFY_EMAIL'],
    '公開の前で、STRIPE_SECRET が live の鍵' => [['services.stripe.secret' => 'rk_live_not_a_real_key'], 'STRIPE_SECRET'],
    '公開の前で、STRIPE_SECRET が制限なしの live の鍵' => [['services.stripe.secret' => 'sk_live_not_a_real_key'], 'STRIPE_SECRET'],
    '公開の前で、STRIPE_SECRET が公開できる test の鍵' => [['services.stripe.secret' => 'pk_test_not_a_real_key'], 'STRIPE_SECRET'],
    '公開の前で、STRIPE_SECRET が公開できる live の鍵' => [['services.stripe.secret' => 'pk_live_not_a_real_key'], 'STRIPE_SECRET'],
    '公開の前で、STRIPE_SECRET が頭だけ' => [['services.stripe.secret' => 'rk_test_'], 'STRIPE_SECRET'],
    '公開の前で、STRIPE_SECRET が制限なしの test の頭だけ' => [['services.stripe.secret' => 'sk_test_'], 'STRIPE_SECRET'],
    '公開の前で、STRIPE_SECRET の頭が大文字' => [['services.stripe.secret' => 'SK_TEST_not_a_real_key'], 'STRIPE_SECRET'],
    '公開の前で、STRIPE_SECRET の頭の前に空白' => [['services.stripe.secret' => ' sk_test_not_a_real_key'], 'STRIPE_SECRET'],
    '公開の前で、STRIPE_SECRET に空白' => [['services.stripe.secret' => 'rk_test_abc def'], 'STRIPE_SECRET'],
    '公開の前で、STRIPE_WEBHOOK_SECRET の頭が違う' => [['services.stripe.webhook_secret' => 'wh_not_a_real_secret'], 'STRIPE_WEBHOOK_SECRET'],
    '公開の前で、STRIPE_ACCOUNT_ID の頭が違う' => [['services.stripe.account_id' => 'acc_notarealaccount'], 'STRIPE_ACCOUNT_ID'],
    '公開の前で、STRIPE_ACCOUNT_ID が文字列でない' => [['services.stripe.account_id' => true], 'STRIPE_ACCOUNT_ID'],
    '公開の後で、STRIPE_SECRET が test の鍵' => [['hirutasu.launched' => true], 'STRIPE_SECRET'],
    '公開の後で、STRIPE_SECRET が公開できる live の鍵' => [['hirutasu.launched' => true, 'services.stripe.secret' => 'pk_live_not_a_real_key'], 'STRIPE_SECRET'],
    '公開の後で、STRIPE_SECRET が空' => [['hirutasu.launched' => true, 'services.stripe.secret' => ''], 'STRIPE_SECRET'],
    '公開の後で、STRIPE_WEBHOOK_SECRET が無い' => [[...PRODUCTION_ENV_LAUNCHED_LIVE, 'services.stripe.webhook_secret' => null], 'STRIPE_WEBHOOK_SECRET'],
    '公開の後で、STRIPE_ACCOUNT_ID が空' => [[...PRODUCTION_ENV_LAUNCHED_LIVE, 'services.stripe.account_id' => ''], 'STRIPE_ACCOUNT_ID'],
    '公開の後で、STRIPE_WEBHOOK_SECRET の頭が違う' => [[...PRODUCTION_ENV_LAUNCHED_LIVE, 'services.stripe.webhook_secret' => 'rk_live_x'], 'STRIPE_WEBHOOK_SECRET'],
]);

it('鍵の形の問題の文は、そのときに受ける頭を全部出す（:dataset）', function (bool $launched, string $secret, string $shown): void {
    $problems = ProductionEnvCheck::problems(productionConfig([
        'hirutasu.launched' => $launched,
        'services.stripe.secret' => $secret,
    ]));

    expect($problems)->toBe(["STRIPE_SECRET の形が違います（{$shown} で始まる値にしてください）。"]);
})->with([
    '公開の前は rk_test_ か sk_test_' => [false, 'rk_live_not_a_real_key', 'rk_test_ か sk_test_'],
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
