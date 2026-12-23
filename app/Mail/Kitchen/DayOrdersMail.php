<?php

declare(strict_types=1);

namespace App\Mail\Kitchen;

use App\Mail\QueuedMailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use RuntimeException;
use Throwable;

/**
 * 店への発注の知らせ（設計書 §6-2 K-14・§12-2・§6-4 S-1）。締めでお弁当の日の注文が確定したときに、店×お弁当の日で 1 通。text だけで送る。
 * 載せるのは合計・品目ごとの数・現場ごとの受取番号と品目×数・店の画面のリンクだけ。注文者の情報・金額・決済の ID を載せない（受け取る口も持たない）。
 * 締めのコマンド（CutoffDispatcher）が tx の外で sendNow で送る（キューに任せない・§9-7）。QueuedMailable を継ぐのは、app/Mail の決まりにそろえるため。
 * 日付は呼ぶ側が JST の字にして渡す（JST への変換は Domain の 1 か所でする・設計書 §8）。
 */
final class DayOrdersMail extends QueuedMailable
{
    /**
     * @param  string  $serviceDate  お弁当の日（「12/23（水）」）
     * @param  list<array{name: string, quantity: int}>  $items  品目ごとの数
     * @param  list<array{name: string, address: string, total: int, orders: list<array{receiptNumber: string, lines: list<array{name: string, quantity: int}>}>}>  $sites  現場ごとの注文（受取番号の順）
     * @param  string  $kitchenUrl  店の画面
     */
    public function __construct(
        public readonly string $kitchenName,
        public readonly string $serviceDate,
        public readonly int $total,
        public readonly array $items,
        public readonly array $sites,
        public readonly string $kitchenUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "【ひるたす】ご注文 {$this->serviceDate}分・合計 {$this->total} 食");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.kitchen.day-orders');
    }

    /**
     * 送る。失敗したら、例外の種類だけの例外に替える（元の例外を付けない）。
     * 宛先は店が入れた字で、形の誤りや Resend の断りの文に入りうる。呼ぶ側はその文をログに残すことがある。
     */
    public function send($mailer)
    {
        try {
            return parent::send($mailer);
        } catch (Throwable $e) {
            throw new RuntimeException('発注の知らせを送れませんでした（'.$e::class.'）。');
        }
    }
}
