<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * 本番の起動の確かめを通る config の値（ドット区切りのキー）。
 * 鍵はテストだけの決まった値で、秘密ではない。
 */
final class ProductionConfig
{
    /**
     * @return array<string, mixed>
     */
    public static function ready(): array
    {
        return [
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'app.url' => 'https://hirutasu.example.jp',
            'hirutasu.pii.encryption_key' => base64_encode(str_repeat('a', 32)),
            'hirutasu.pii.index_key' => base64_encode(str_repeat('b', 32)),
            'session.driver' => 'database',
            'session.secure' => true,
            'session.cookie' => '__Host-hirutasu_session',
            'session.domain' => null,
            'session.path' => '/',
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'session.encrypt' => true,
            'cache.default' => 'database',
            'queue.default' => 'database',
            'logging.default' => 'daily',
            'logging.channels.daily.max_files' => 14,
            'hirutasu.launched' => false,
            'mail.default' => 'resend',
            'services.resend.key' => 'resend-test-key-not-secret',
            'mail.from.address' => 'noreply@hirutasu.web7.tokyo',
            'hirutasu.alert_email' => 'alert@hirutasu.web7.tokyo',
            'hirutasu.operator_notify_email' => 'operator@hirutasu.web7.tokyo',
            // 公開の前（launched=false）の形。公開の後の試験では secret を rk_live_ にする。
            'services.stripe.secret' => 'rk_test_not_a_real_key',
            'services.stripe.webhook_secret' => 'whsec_not_a_real_secret',
            'services.stripe.account_id' => 'acct_notarealaccount',
        ];
    }
}
