<?php

declare(strict_types=1);

namespace App\Mail\Kitchen;

use App\Mail\QueuedMailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 店のオーナーのパスワードを決め直すリンクのメール（設計書 §11-4 の 7）。text だけで送る。
 * リンクは呼ぶ側が組んで渡す（/kitchen/reset?token=…&email=…）。
 * リンクにトークンとメールが入るので、キューの表には暗号にして積む（QueuedMailable）。
 */
final class PasswordResetMail extends QueuedMailable
{
    public function __construct(
        public readonly string $resetUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【ひるたす】パスワードの再設定');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.kitchen.password-reset');
    }
}
