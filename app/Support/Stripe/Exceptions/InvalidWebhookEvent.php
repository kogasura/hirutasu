<?php

declare(strict_types=1);

namespace App\Support\Stripe\Exceptions;

use RuntimeException;

/**
 * Webhook の署名が無い・通らない・古い、または本文がイベントの形でない（返すのは 400・設計書 §12-1）。
 * メッセージは決まった文だけ。SDK の文（秘密の末尾 4 文字が入りうる）と本文は載せない。
 */
final class InvalidWebhookEvent extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Stripe の Webhook の署名か本文が正しくありません。');
    }
}
