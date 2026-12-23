<?php

declare(strict_types=1);

namespace App\Mail\Kitchen;

use App\Mail\QueuedMailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 運営者がお店を招待するメール。text だけで送る。
 * リンクは呼ぶ側が組んで渡す（/kitchen/welcome?token=…）。期限は 72 時間（KitchenInvitation）。
 * リンクにトークンが入るので、キューの表には暗号にして積む（QueuedMailable）。
 */
final class InvitationMail extends QueuedMailable
{
    public function __construct(
        public readonly string $inviteUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【ひるたす】お店の登録のご案内');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.kitchen.invitation');
    }
}
