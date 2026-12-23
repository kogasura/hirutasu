<?php

declare(strict_types=1);

namespace App\Mail\Ops;

use App\Mail\QueuedMailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 店が「お店を始める」を押したときの、運営者への知らせ（設計書 §6-1 O-8・§12-2）。text だけで送る。
 * 載せるのは店の名前・日時・id だけ。オーナーのメール・電話・氏名を載せない（受け取る口も持たない）。
 * 日時は呼ぶ側が JST の字にして渡す（JST への変換は Domain の 1 か所でする・設計書 §8）。
 */
final class KitchenStartedNoticeMail extends QueuedMailable
{
    public function __construct(
        public readonly string $kitchenName,
        public readonly string $startedAtJst,
        public readonly int $kitchenId,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【ひるたす】店の登録の知らせ');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.ops.kitchen-started-notice');
    }
}
