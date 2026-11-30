<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Services\Order\StripeEventHandler;
use App\Support\Stripe\Exceptions\InvalidWebhookEvent;
use App\Support\Stripe\StripeGateway;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Stripe の Webhook の受け口（POST /stripe/webhook・設計書 §12-1）。返すのは 4 つだけ:
 * - 503: Stripe の env（鍵・Webhook の秘密・アカウント）がそろっていない（M3 の計画 A-10）。Stripe が後で送り直す。
 * - 400: 署名が無い・通らない・古い、または本文がイベントの形でない。**4xx はこれだけ**（続くと Stripe が口を止めうる）。
 * - 200: 署名の検証に通った通知は全部（扱わない種類・この app とこの環境の注文でない・livemode 違いも、状態を変えずに 200）。
 * - 500: 処理が落ちた（DB が落ちた・ロック待ちが切れたなど）。例外はそのまま外へ出し、Laravel が記録して 500 を返す。Stripe が送り直す。
 * 署名は生の本文で確かめる。本文と見出しはログに出さない。
 */
final class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, StripeGateway $stripe, StripeEventHandler $handler): Response
    {
        if (! $stripe->isConfigured()) {
            return response('', 503);
        }

        $signature = $request->header('Stripe-Signature');

        if (! is_string($signature) || $signature === '') {
            return response('', 400);
        }

        try {
            $event = $stripe->constructWebhookEvent($request->getContent(), $signature);
        } catch (InvalidWebhookEvent) {
            return response('', 400);
        }

        $handler->handle($event);

        return response('', 200);
    }
}
