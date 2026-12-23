<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 新しい端末でログインするときの確認コードのメール（D-105・設計書 §12-2）。店のオーナーと運営者の両方に送る。text だけで送る。
 * 宛先はログインのメール（店の notify_email ではない）。コードは件名に入れない（ロック画面の通知に出さないため）。
 * App\Services\Auth\LoginCodes が tx の外で sendNow で送る（キューに任せない・§9-7）。
 * 送れたかをその場で知り、送れなければ入れないため。コードを jobs・failed_jobs に残さないため。
 * QueuedMailable を継ぐのは、app/Mail の決まりにそろえるため。
 */
final class LoginCodeMail extends QueuedMailable
{
    /**
     * @param  string  $code  6 桁の確認コード
     * @param  string  $forgotUrl  パスワードを決め直す画面（心当たりが無いとき）
     */
    public function __construct(
        #[\SensitiveParameter] public readonly string $code,
        public readonly string $forgotUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '【ひるたす】ログインの確認コード');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.login-code');
    }
}
