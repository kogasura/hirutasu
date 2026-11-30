<?php

declare(strict_types=1);

use App\Http\Controllers\Webhook\StripeWebhookController;
use Illuminate\Support\Facades\Route;

/*
| Stripe の Webhook の受け口（設計書 §12-1・§11-1・M3 の計画 PR-11a）。公開の組（routes/web.php が name の頭 public. を付ける）。
| 署名は生の本文で確かめる（StripeWebhookController）。ログインを見ない。
| web の組の middleware（セッション・CSRF・クッキー）を外す（/health と同じ形）。CSRF の検査を外すのはこの route だけ（§11-1）。
| throttle は付けない。返す 4xx は署名の 400 だけにする（429 が続くと Stripe が口を止めうる・§12-1）。
| 外した 2 つは tests/Guard/RouteCoverageTest.php の表に名前で書く。
*/
Route::post('/stripe/webhook', StripeWebhookController::class)
    ->withoutMiddleware('web')
    ->name('stripe.webhook');
