<?php

declare(strict_types=1);

namespace App\Mail\Kitchen;

use App\Mail\QueuedMailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 登録しようとしたメールに、もうオーナーがいるときのメール（設計書 §11-4 の 3）。text だけで送る。
 * ログインと再設定の URL は呼ぶ側が組んで渡す（/kitchen/login・/kitchen/forgot）。
 */
final class AlreadyRegisteredMail extends QueuedMailable
{
    public function __construct(
        public readonly string $loginUrl,
        public readonly string $forgotUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【ひるたす】もう登録があります');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.kitchen.already-registered');
    }
}
