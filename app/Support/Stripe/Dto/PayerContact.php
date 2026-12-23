<?php

declare(strict_types=1);

namespace App\Support\Stripe\Dto;

use SensitiveParameter;

/**
 * 決済画面から写す、注文完了のメール（設計書 §12-2・D-79）に要る物だけ。注文完了のメールのほかに使わない。
 * メールは PII、完了画面の URL はトークンを含む。DB・監査・ログに書かない（キューの表には暗号にして積む・QueuedMailable）。
 */
final readonly class PayerContact
{
    /**
     * @param  string  $email  注文者が決済画面で入れたメール
     * @param  ?string  $orderUrl  注文の完了画面の URL（決済画面の success_url）。ひるたすはトークンのハッシュしか持たないので、ここから取る
     */
    public function __construct(
        #[SensitiveParameter] public string $email,
        #[SensitiveParameter] public ?string $orderUrl,
    ) {}
}
