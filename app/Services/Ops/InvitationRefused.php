<?php

declare(strict_types=1);

namespace App\Services\Ops;

use DomainException;

/**
 * 運営者とお店を招待できないときの例外（設計書 §11-4・§11-5・§4-2）。
 * メールが使われているときは、運営者とオーナーのどちらに当たったかを文に出さない。
 */
final class InvitationRefused extends DomainException
{
    public function __construct(string $message = 'このメールは使えません。')
    {
        parent::__construct($message);
    }
}
