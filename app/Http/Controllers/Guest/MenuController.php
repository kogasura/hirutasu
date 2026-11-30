<?php

declare(strict_types=1);

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Services\Guest\GuestAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;

/**
 * 注文者の入口（G-01・/g/{token}・設計書 §13-2・§11-1）。ログインを見ない。
 * レート制限（IP → QR のトークン）は route の middleware が、表を引く前に掛ける。
 * 開けない QR は、理由を出し分けず一律 404（D-42・GuestAccess）。
 * この PR は枠だけ（試験中の帯・現場名・店・販売と調理の行・表記とプライバシーへのリンク）。中身は M3 の計画 PR-7b。
 * URL に QR のトークンが載るので、公開の前も後も X-Robots-Tag: noindex を付け、検索の索引に入れない（設計書 §9-10）。
 * 公開の前の <meta name="robots"> は layouts.app が全部のページに付ける（こちらとは別）。
 */
final class MenuController extends Controller
{
    public function show(#[\SensitiveParameter] string $token, GuestAccess $access): Response
    {
        $entry = $access->find($token, CarbonImmutable::now('UTC'));

        if ($entry === null) {
            abort(404);
        }

        return response()->view('g.menu', [
            'launched' => config('hirutasu.launched') === true,
            'site' => $entry['site'],
            'kitchen' => $entry['kitchen'],
            'seller' => $entry['seller'],
        ])->header('X-Robots-Tag', 'noindex');
    }
}
