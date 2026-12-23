<?php

declare(strict_types=1);

namespace App\Mail\Kitchen;

use App\Mail\QueuedMailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 店の登録を続けるリンクのメール（設計書 §11-4 の 3）。text だけで送る。
 * リンクは呼ぶ側が組んで渡す（/kitchen/welcome?token=…）。期限は 24 時間。
 * リンクにトークンが入るので、キューの表には暗号にして積む（QueuedMailable）。
 */
final class SignupLinkMail extends QueuedMailable
{
    public function __construct(
        public readonly string $signupUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【ひるたす】登録の続き');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.kitchen.signup-link');
    }
}
