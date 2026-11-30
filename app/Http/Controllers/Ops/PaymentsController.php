<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\View\View;

/**
 * 決済の準備状況（設計書 §6-1 O-13・§13-2）。Stripe の 3 つの env が書いてあるかだけを出す。
 * 値も頭の文字も view へ渡さない（渡すのは有無の bool だけ）。
 * 形の確かめは本番の起動で ProductionEnvCheck がする（形が違えば起動が止まる）ので、ここでは見ない。
 */
final class PaymentsController extends Controller
{
    /** 出す env（config のキー => env のキー名）。並びは画面の順 */
    private const array KEYS = [
        'services.stripe.secret' => 'STRIPE_SECRET',
        'services.stripe.webhook_secret' => 'STRIPE_WEBHOOK_SECRET',
        'services.stripe.account_id' => 'STRIPE_ACCOUNT_ID',
    ];

    public function __invoke(Repository $config): View
    {
        $rows = [];

        foreach (self::KEYS as $configKey => $env) {
            $value = $config->get($configKey);
            // 空の扱いは ProductionEnvCheck と同じ（文字列でない値と '' は無い）
            $rows[] = ['env' => $env, 'present' => is_string($value) && $value !== ''];
        }

        return view('ops.payments', ['rows' => $rows]);
    }
}
