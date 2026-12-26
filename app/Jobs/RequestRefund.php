<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Audit\ActorType;
use App\Services\Order\RefundRequester;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 注文 1 件の返金か、仮押さえの解除を、キューで頼む（設計書 §12-1・M3 の計画 A-14・PR-9・D-116）。1 件 1 ジョブ。
 * 注文者の取消（要求の中で Stripe を待たない）と、M4 の一括返金が使う。中身は RefundRequester と同じ。
 * 積むのはトランザクションを閉じた後（Stripe を呼ぶ間に tx を持たない）。
 * ジョブは店の文脈を持たないので、モデルでなく注文 ID を運ぶ。積む中身に PII は無い。
 */
final class RequestRefund implements ShouldQueue
{
    use Queueable;

    /**
     * 試す回数（最初の 1 回を含めて 3 回）。頼み損ねは RefundRequester が握るので、やり直すのは DB が落ちたときなど。
     * 同じ冪等キーで頼むので、やり直しても二重に返金しない。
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
     * @param  ActorType  $actor  積んだ側（取消は GUEST・一括返金は OPERATOR）。監査の行に書く
     */
    public function __construct(
        public readonly int $orderId,
        public readonly ActorType $actor,
    ) {}

    public function handle(RefundRequester $requester): void
    {
        $requester->requestById($this->orderId, $this->actor);
    }
}
