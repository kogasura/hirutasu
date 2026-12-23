<?php

declare(strict_types=1);

namespace App\Mail\Guest;

use App\Mail\QueuedMailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use RuntimeException;
use Throwable;

/**
 * 注文者への注文完了のメール（設計書 §12-2・D-79）。text だけで送る。
 * 宛先と、完了画面のトークンの入ったリンクがあるので、キューの表には暗号にして積む（QueuedMailable）。
 */
final class OrderPaidMail extends QueuedMailable
{
    /**
     * @param  string  $receiptNumber  受取番号（「A-0123」・Order::receiptNumber）
     * @param  list<array{name: string, quantity: int, amount: int}>  $lines
     * @param  ?string  $orderUrl  完了画面。無ければリンクの段を出さない
     * @param  bool  $trial  試験の注文（お金が動いていない）
     * @param  bool  $cancelable  積んだ時に取り消せるか（締切の後に支払いが届いた注文は取り消せない）
     */
    public function __construct(
        public readonly string $receiptNumber,
        public readonly string $serviceDate,
        public readonly string $siteName,
        public readonly string $kitchenName,
        public readonly array $lines,
        public readonly int $amount,
        public readonly string $cancelUntil,
        public readonly ?string $orderUrl,
        public readonly bool $trial,
        public readonly bool $cancelable,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->trial ? '【試験】' : '')."【ひるたす】受取番号 {$this->receiptNumber}・{$this->serviceDate}のお弁当");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.guest.order-paid');
    }

    /**
     * 送る。失敗したら、例外の種類だけの例外に替える（元の例外を付けない）。
     * 宛先は注文者が自由に入れる字で、形の誤りや Resend の断りの文に入りうる。worker はその文をログと failed_jobs に平文で残す。
     */
    public function send($mailer)
    {
        try {
            return parent::send($mailer);
        } catch (Throwable $e) {
            throw new RuntimeException('注文完了のメールを送れませんでした（'.$e::class.'）。');
        }
    }
}
