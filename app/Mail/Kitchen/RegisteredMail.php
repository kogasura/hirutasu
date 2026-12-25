<?php

declare(strict_types=1);

namespace App\Mail\Kitchen;

use App\Mail\QueuedMailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * お店の登録（パスワードを決める）が済んだときのメール。text だけで送る。
 * 次から入る所（/kitchen/login）と、忘れたときの所（/kitchen/forgot）を知らせる。パスワードは載せない。
 * URL は呼ぶ側が組んで渡す。
 */
final class RegisteredMail extends QueuedMailable
{
    public function __construct(
        public readonly string $loginUrl,
        public readonly string $forgotUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【ひるたす】お店の登録が済みました');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.kitchen.registered');
    }
}
