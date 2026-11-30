<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Domain\Audit\ActorType;
use App\Support\Stripe\Dto\WebhookEvent;
use App\Support\Stripe\StripeGateway;
use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Facades\Log;

/**
 * 署名を確かめた Stripe のイベントを、種類ごとに振り分ける（設計書 §12-1・M3 の計画 PR-11a）。
 * この PR が扱うのは、支払いが届いた 2 つ（checkout.session.completed・checkout.session.async_payment_succeeded）だけ。
 * 残りの 5 つ（expired・refund.*・charge.refunded）は PR-11b が足す。それまでは何もしない。
 *
 * 扱う前に、この app とこの環境の注文かを見る（M3 の計画 A-20）。次のどれかなら何もしない（呼ぶ側は 200 を返す）:
 * - livemode が今の鍵と違う（設計書 §9-10・§12）。
 * - metadata の app が StripeGateway::APP でない・env が今の APP_ENV でない（手元と公開前の本番が同じテストのアカウントを使う・A-19）。
 * - 注文 ID・決済画面の ID が無い。payment_status が paid でない。
 * 決済画面の ID と PaymentIntent が注文の行と一致するかは、ロックの下で PaymentRecorder が見る。
 *
 * ログには種類と理由だけを出す。注文 ID・決済の ID・customer_details（メールなど）を出さない。
 */
final class StripeEventHandler
{
    /** 支払いが届いたイベント */
    private const array PAID_EVENTS = ['checkout.session.completed', 'checkout.session.async_payment_succeeded'];

    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly PaymentRecorder $recorder,
        #[Config('app.env')] private readonly ?string $environment = null,
    ) {}

    public function handle(WebhookEvent $event): void
    {
        if (in_array($event->type, self::PAID_EVENTS, true)) {
            $this->paymentArrived($event);
        }
    }

    private function paymentArrived(WebhookEvent $event): void
    {
        $reason = match (true) {
            $event->livemode !== $this->stripe->livemode() => 'livemode が今の鍵と違う',
            $event->app !== StripeGateway::APP => 'app の印が違う',
            $this->environment === null || $event->env !== $this->environment => 'env が違う',
            $event->paymentStatus !== 'paid' => '支払いが済んでいない',
            default => null,
        };

        if ($reason !== null || $event->orderId === null || $event->sessionId === null) {
            Log::info('Stripe の通知を扱わずに受けました。', ['type' => $event->type, 'reason' => $reason ?? '注文 ID か決済画面の ID が無い']);

            return;
        }

        $this->recorder->record(
            orderId: $event->orderId,
            sessionId: $event->sessionId,
            paymentIntentId: $event->paymentIntentId,
            amountTotal: $event->amountTotal,
            currency: $event->currency,
            actor: ActorType::Webhook,
        );
    }
}
