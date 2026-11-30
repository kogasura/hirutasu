<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;

/**
 * 運営者のホーム（設計書 §13-2・D-41）。行き先の一覧を並べる。
 * 行き先は route があるものだけ出す（まだ作っていない画面は出さない）。
 */
final class HomeController extends Controller
{
    /** 行き先（route の名前 => 字）。並びは画面の順 */
    private const array DESTINATIONS = [
        'ops.kitchens.index' => '店',
        'ops.sites.index' => '現場',
        'ops.orders.index' => '注文',
        'ops.operators.index' => '運営者',
        'ops.legal.index' => '表記',
        'ops.payments.index' => '決済の準備',
    ];

    public function __invoke(): View
    {
        $links = [];

        foreach (self::DESTINATIONS as $name => $label) {
            if (Route::has($name)) {
                $links[] = ['url' => route($name), 'label' => $label];
            }
        }

        return view('ops.home', ['links' => $links]);
    }
}
