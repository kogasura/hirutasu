<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;

/**
 * app/Mail の Mailable の基底。メールは全部キューに積んで送る（設計書 §9-7）。
 * 再試行と打ち切りの値をここで一律に決める。
 * 宛先と本文を平文でキューの表（jobs・failed_jobs）に残さないよう、積む中身を APP_KEY で暗号にする（設計書 §10-5）。
 * failed_jobs の exception の文は暗号にならない。送り手の例外の文に宛先が出ることがある。
 */
abstract class QueuedMailable extends Mailable implements ShouldBeEncrypted, ShouldQueue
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
     * ジョブの打ち切り（二重の守り）。1 通 10 秒の打ち切りは HTTP の側（ResendClientFactory）で掛ける。
     * ジョブの打ち切りは、worker の PHP に pcntl があるときだけ効く。HTTP より長くして、
     * 先に HTTP の例外を起こし、backoff の道で試し直させる。
     *
     * @var int
     */
    public $timeout = 15;
}
