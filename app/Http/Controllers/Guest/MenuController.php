<?php

declare(strict_types=1);

namespace App\Http\Controllers\Guest;

use App\Domain\Site\Campaign;
use App\Domain\Time\JstDate;
use App\Http\Controllers\Controller;
use App\Services\Guest\GuestAccess;
use App\Services\Guest\GuestMenu;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * 注文者のメニュー（G-01・/g/{token}・設計書 §13-2・§11-1）。ログインを見ない。
 * レート制限（IP → QR のトークン）は route の middleware が、表を引く前に掛ける。
 * 開けない QR は、理由を出し分けず一律 404（D-42・GuestAccess）。
 * 中身（受付中のお弁当の日・品目・売値・写真）は GuestMenu が組む。選ぶ日は ?date=Y-m-d（受付中の日でなければ品目のある近い日）。
 * キャンペーンの帯の字と終わりの日の添え字（D-114・出さないときは null）は Campaign が、現場の設定と今日（JST）から決める。
 * 日のリンクは同じパスへの ?date=… だけにし、トークンを画面に書かない。
 * 「決済へ」は同じ URL への POST（OrderController::store）。
 * URL に QR のトークンが載るので、公開の前も後も X-Robots-Tag: noindex を付け、検索の索引に入れない（設計書 §9-10）。
 * <meta name="robots"> は layouts.app が SearchIndexing の判定で付ける（公開の前も後も・こちらとは別）。
 */
final class MenuController extends Controller
{
    public function show(#[\SensitiveParameter] string $token, Request $request, GuestAccess $access, GuestMenu $menu): Response
    {
        $now = CarbonImmutable::now('UTC');
        $entry = $access->find($token, $now);

        if ($entry === null) {
            abort(404);
        }

        $date = $request->query('date');

        return response()->view('g.menu', [
            'launched' => config('hirutasu.launched') === true,
            'site' => $entry['site'],
            'kitchen' => $entry['kitchen'],
            'campaign' => Campaign::banner($entry['site']->campaign_on, $entry['site']->campaign_ends_on, JstDate::dateOf($now)),
            'menu' => $menu->build($entry['kitchen'], $entry['site'], $now, is_string($date) ? $date : null),
        ])->header('X-Robots-Tag', 'noindex');
    }
}
