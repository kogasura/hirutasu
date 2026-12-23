<?php

declare(strict_types=1);

namespace App\Mail\Ops;

use App\Mail\QueuedMailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 運営者のパスワードを決め直すリンクのメール（設計書 §11-5 の 4）。text だけで送る。
 * リンクは呼ぶ側が組んで渡す。
 * リンクにトークンが入るので、キューの表には暗号にして積む（QueuedMailable）。
 */
final class PasswordResetMail extends QueuedMailable
{
    public function __construct(
        public readonly string $resetUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【ひるたす】運営者のパスワードの再設定');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.ops.password-reset');
    }
}
