<?php

declare(strict_types=1);

namespace App\Mail\Ops;

use App\Mail\QueuedMailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 運営者の招待のメール（設計書 §11-5 の 1〜3）。text だけで送る。
 * リンクは呼ぶ側が組んで渡す（/ops/welcome?token=…&email=…）。期限は 72 時間。
 * リンクにトークンとメールが入るので、キューの表には暗号にして積む（QueuedMailable）。
 */
final class InviteMail extends QueuedMailable
{
    public function __construct(
        public readonly string $inviteUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【ひるたす】運営者の招待');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.ops.invite');
    }
}
