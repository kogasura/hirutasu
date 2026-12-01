<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Crypto\InvalidPiiKey;
use App\Support\Crypto\PiiKeys;
use Illuminate\Contracts\Config\Repository;
use RuntimeException;

/**
 * 本番で起動するときに、設定がそろっているかを確かめる。
 * env() は使わず、config の値で見る。問題は env のキー名と理由だけで書き、値は出さない。
 * Stripe の 3 つは、公開の前（HIRUTASU_LAUNCHED=false）は空を許し、値があるときだけ形を見る。
 * 公開の後（true）は 3 つとも必須で、鍵は live の鍵（rk_live_・sk_live_・M3 の計画 A-10・設計書 D-48）。
 */
final class ProductionEnvCheck
{
    /**
     * config の値が === で一致しなければならない物。config のキー => [env のキー名, 決まった値]。
     *
     * @var array<string, array{string, string|bool}>
     */
    private const array EXPECTED = [
        'session.driver' => ['SESSION_DRIVER', 'database'],
        'session.secure' => ['SESSION_SECURE_COOKIE', true],
        'session.cookie' => ['SESSION_COOKIE', '__Host-hirutasu_session'],
        'session.path' => ['SESSION_PATH', '/'], // __Host- の cookie は Path が / でなければならない。
        'session.http_only' => ['SESSION_HTTP_ONLY', true],
        'session.same_site' => ['SESSION_SAME_SITE', 'lax'],
        'session.encrypt' => ['SESSION_ENCRYPT', true], // URL のトークンとメールが sessions の表に生で残らないように。
        'cache.default' => ['CACHE_STORE', 'database'],
        'queue.default' => ['QUEUE_CONNECTION', 'database'],
        'logging.default' => ['LOG_CHANNEL', 'daily'],
        'mail.default' => ['MAIL_MAILER', 'resend'],
    ];

    /**
     * 空であってはならない物。config のキー => env のキー名。
     *
     * @var array<string, string>
     */
    private const array REQUIRED = [
        'services.resend.key' => 'RESEND_API_KEY',
    ];

    /**
     * メールアドレスの形でなければならない物。config のキー => env のキー名。
     *
     * @var array<string, string>
     */
    private const array EMAILS = [
        'mail.from.address' => 'MAIL_FROM_ADDRESS',
        'hirutasu.alert_email' => 'ALERT_EMAIL',
        'hirutasu.operator_notify_email' => 'OPERATOR_NOTIFY_EMAIL',
    ];

    /**
     * Stripe の値の頭。config のキー => [env のキー名, 公開の前に受ける頭, 公開の後に受ける頭]。
     * 公開の前の本番で live の鍵を、公開の後で test の鍵を不備にする。
     * 公開の前は test の鍵（rk_test_・sk_test_）、公開の後は live の鍵（rk_live_・sk_live_）を受ける。
     * ユーザーは Stripe のダッシュボードに入れず、制限付きの鍵を作れないので、渡された制限なしの鍵も受ける（ユーザーの決定・設計書 D-48）。
     *
     * @var array<string, array{string, non-empty-list<string>, non-empty-list<string>}>
     */
    private const array STRIPE = [
        'services.stripe.secret' => ['STRIPE_SECRET', ['rk_test_', 'sk_test_'], ['rk_live_', 'sk_live_']],
        'services.stripe.webhook_secret' => ['STRIPE_WEBHOOK_SECRET', ['whsec_'], ['whsec_']],
        'services.stripe.account_id' => ['STRIPE_ACCOUNT_ID', ['acct_'], ['acct_']],
    ];

    private const int LOG_DAILY_DAYS = 14;

    /**
     * 足りない・違う設定の一覧。そろっていれば空。
     *
     * @return list<string>
     */
    public static function problems(Repository $config): array
    {
        $problems = [];

        if ($config->get('app.debug') !== false) {
            $problems[] = 'APP_DEBUG を false にしてください。';
        }

        $key = $config->get('app.key');
        if (! is_string($key) || $key === '') {
            $problems[] = 'APP_KEY が空です。';
        }

        $url = $config->get('app.url');
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            $problems[] = 'APP_URL が https:// で始まっていません。';
        }

        try {
            PiiKeys::fromConfig($config);
        } catch (InvalidPiiKey $e) {
            $problems[] = $e->getMessage();
        }

        foreach (self::EXPECTED as $configKey => [$env, $expected]) {
            if ($config->get($configKey) !== $expected) {
                $shown = is_bool($expected) ? var_export($expected, true) : $expected; // true は 'true' と出す
                $problems[] = "{$env} を {$shown} にしてください。";
            }
        }

        foreach (self::REQUIRED as $configKey => $env) {
            $value = $config->get($configKey);
            if (! is_string($value) || $value === '') {
                $problems[] = "{$env} が空です。";
            }
        }

        foreach (self::EMAILS as $configKey => $env) {
            $value = $config->get($configKey);
            if (! is_string($value) || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                $problems[] = "{$env} をメールアドレスの形で書いてください。";
            } elseif (self::isExampleDomain($value)) {
                // .env.example の hello@example.com を写したままだと、Resend が断って全部のメールが落ちる。
                $problems[] = "{$env} が例の住所（example.com など）のままです。";
            }
        }

        // __Host- の cookie は Domain を付けられない。
        $domain = $config->get('session.domain');
        if ($domain !== null && $domain !== '') {
            $problems[] = 'SESSION_DOMAIN を空にしてください（__Host- の cookie は Domain を付けられません）。';
        }

        // config/logging.php の daily は、残す日数を max_files に持つ。
        // LOG_DAILY_DAYS を .env に書くと文字列の '14' になるので、文字列も受ける。
        $days = $config->get('logging.channels.daily.max_files');
        if ($days !== self::LOG_DAILY_DAYS && $days !== (string) self::LOG_DAILY_DAYS) {
            $problems[] = 'LOG_DAILY_DAYS を '.self::LOG_DAILY_DAYS.' にしてください。';
        }

        if (! is_bool($config->get('hirutasu.launched'))) {
            $problems[] = 'HIRUTASU_LAUNCHED を true か false で書いてください。';
        }

        return [...$problems, ...self::stripeProblems($config)];
    }

    /**
     * Stripe の 3 つの問題。HIRUTASU_LAUNCHED が true か false でないときは、公開の前として見る（その問題は別に出る）。
     *
     * @return list<string>
     */
    private static function stripeProblems(Repository $config): array
    {
        $launched = $config->get('hirutasu.launched') === true;
        $problems = [];

        foreach (self::STRIPE as $configKey => [$env, $prefixesBefore, $prefixesAfter]) {
            $value = $config->get($configKey);

            if ($value === null || $value === '') {
                if ($launched) {
                    $problems[] = "{$env} が空です（公開の後は必須です）。";
                }

                continue;
            }

            $prefixes = $launched ? $prefixesAfter : $prefixesBefore;
            $quoted = implode('|', array_map(static fn (string $prefix): string => preg_quote($prefix, '/'), $prefixes));
            // どれかの頭のあとに 1 文字以上あり、空白（引用符の付け忘れ・行の終わりの空白）を含まない。
            if (! is_string($value) || preg_match('/\A(?:'.$quoted.')\S+\z/', $value) !== 1) {
                $shown = implode(' か ', $prefixes);
                $problems[] = "{$env} の形が違います（{$shown} で始まる値にしてください）。";
            }
        }

        return $problems;
    }

    /**
     * 問題が 1 つでもあれば、全部をまとめて 1 回で投げる。
     *
     * @throws RuntimeException
     */
    public static function assertReady(Repository $config): void
    {
        $problems = self::problems($config);

        if ($problems === []) {
            return;
        }

        throw new RuntimeException(
            '本番の設定が足りないので起動を止めました（'.count($problems).' 件）。'
            .PHP_EOL.'- '.implode(PHP_EOL.'- ', $problems)
        );
    }

    /**
     * 例示や試験のためのドメイン（RFC 2606・RFC 6761）か。
     */
    private static function isExampleDomain(string $email): bool
    {
        $domain = strtolower(substr($email, (int) strrpos($email, '@') + 1));

        if (in_array($domain, ['example.com', 'example.net', 'example.org', 'example.jp', 'localhost'], true)) {
            return true;
        }

        foreach (['.example', '.test', '.invalid', '.localhost', '.example.com', '.example.net', '.example.org', '.example.jp'] as $suffix) {
            if (str_ends_with($domain, $suffix)) {
                return true;
            }
        }

        return false;
    }
}
