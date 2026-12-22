<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

uses(RefreshDatabase::class);

// 店のオーナーへのメール（登録のリンク・招待・もう登録がある・再設定）。設計書 §11-4・§12-2。
// 店と運営者の 7 つのメールに共通の決まり（差出人と text）を、ここで確かめる（キューと暗号は MailableQueueTest）。dataset は tests/Datasets/AuthMails.php。

it('差出人は config の mail.from で、text だけで送り、本文に渡したリンクがそのまま 1 行で入る', function (Closure $make, string $to, array $plain, array $links): void {
    config(['mail.from.address' => 'noreply@hirutasu.example.jp']);

    Mail::to($to)->sendNow($make());

    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(1);
    $email = $messages[0]->getOriginalMessage();
    assert($email instanceof Email);
    expect($email->getFrom()[0]->getAddress())->toBe('noreply@hirutasu.example.jp')
        ->and($email->getHtmlBody())->toBeNull();

    $lines = explode("\n", (string) $email->getTextBody());
    foreach ($links as $url) {
        // & が &amp; にならず、リンクだけの行がある
        expect($lines)->toContain($url);
    }
})->with('auth mails');
