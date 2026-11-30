<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Kitchen\KitchenSignupService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 店の登録の後の処理（設計書 §11-4 の 2・3）。返事を返した後に、キューで回す。
 * 中身（メール）を平文でキューの表（jobs・failed_jobs）に残さないよう、積む中身を APP_KEY で暗号にする。
 */
final class ProcessKitchenSignup implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * 試す回数（最初の 1 回を含めて 3 回）。QueuedMailable とそろえる。
     * 返事はもう返したので、一時の失敗で黙って登録を落とさないよう、時間をおいて試し直す。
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
     * @param  string  $email  小文字にそろえたメール（SignupRequest で確かめた物）
     * @param  string  $consentVersion  同意した文の版
     * @param  CarbonImmutable  $consentAt  同意のチェックを送った時刻
     */
    public function __construct(
        public readonly string $email,
        public readonly string $consentVersion,
        public readonly CarbonImmutable $consentAt,
    ) {}

    public function handle(KitchenSignupService $service): void
    {
        $service->process($this->email, $this->consentVersion, $this->consentAt, CarbonImmutable::now());
    }
}
