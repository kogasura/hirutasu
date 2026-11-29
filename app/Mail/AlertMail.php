<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 運用アラートのメール（宛先は ALERT_EMAIL）。text だけで送る。
 * 件名と本文に PII（呼び名・電話・メール）・IP・鍵・トークンを入れない。
 * キューの表（jobs・failed_jobs）には暗号にして積む（QueuedMailable）。
 */
final class AlertMail extends QueuedMailable
{
    public function __construct(
        public readonly string $alertSubject,
        public readonly string $alertBody,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->alertSubject);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.alert');
    }
}
