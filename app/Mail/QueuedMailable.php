<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;

/**
 * app/Mail の Mailable の基底。メールは全部キューに積んで送る（設計書 §9-7）。
 * 再試行と打ち切りの値をここで一律に決める。
 */
abstract class QueuedMailable extends Mailable implements ShouldQueue
{
    use Queueable;

    /**
     * 試す回数（最初の 1 回を含めて 3 回）。
     *
     * @var int
     */
    public $tries = 3;

    /**
     * 次に試すまでの秒数。
     *
     * @var int
     */
    public $backoff = 60;

    /**
     * 1 通を 10 秒で打ち切る。
     * Laravel の resend の送り手は HTTP の打ち切りを設定で渡せない（中で素の Guzzle を作る）ので、
     * ジョブの打ち切りで止める。ジョブの打ち切りは、worker の PHP に pcntl があるときだけ効く。
     *
     * @var int
     */
    public $timeout = 10;
}
