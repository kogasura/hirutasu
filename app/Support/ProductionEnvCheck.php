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
 * Stripe は、最初のデプロイの時点で鍵が無いので今は見ない（M3 で足す）。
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
